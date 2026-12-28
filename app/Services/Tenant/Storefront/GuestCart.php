<?php

namespace App\Services\Tenant\Storefront;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class GuestCart
{
    public const string COOKIE = 'aydra_guest_cart';

    public function __construct(
        private readonly PublicCatalog $catalog,
        private readonly GuestCartLifetime $lifetime,
    ) {}

    public function cookieExpiresAt(): CarbonImmutable
    {
        return $this->lifetime->identityDeadline(now(), $this->lifetime->days());
    }

    private function db()
    {
        abort_unless(tenancy()->initialized, 403);

        return DB::connection('tenant');
    }

    private function tokenHash(?string $token): ?string
    {
        return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/D', $token) === 1
            ? hash('sha256', $token) : null;
    }

    /** Return the token to set in the encrypted, host-only cookie. */
    public function add(?string $token, string $productUuid, string $variantUuid, int $quantity, ?string $customization): string
    {
        $db = $this->db();
        $hash = $this->tokenHash($token);
        if ($hash === null || ! $db->table('visitors')->where('token_hash', $hash)->where('expires_at', '>', now())->exists()) {
            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256', $token);
        }

        $db->transaction(function () use ($db, $hash, $productUuid, $variantUuid, $quantity, $customization): void {
            $days = $this->lifetime->days(true);
            $now = now();
            $identityExpires = $this->lifetime->identityDeadline($now, $days);
            $db->table('visitors')->insertOrIgnore([
                'uuid' => (string) Str::uuid(), 'token_hash' => $hash,
                'first_visited_at' => $now, 'last_visited_at' => $now,
                'expires_at' => $identityExpires,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $visitor = $db->table('visitors')->where('token_hash', $hash)->lockForUpdate()->first();
            abort_if($visitor === null || $visitor->expires_at <= $now->toDateTimeString(), 409);
            $db->table('visitors')->where('id', $visitor->id)->update([
                'last_visited_at' => $now, 'expires_at' => max($visitor->expires_at, $identityExpires->toDateTimeString()), 'updated_at' => $now,
            ]);
            $product = $this->catalog->visibleProducts()->where('uuid', $productUuid)->firstOrFail();
            $variant = $product->variants()->where('uuid', $variantUuid)->where('is_active', true)->firstOrFail();
            $text = $this->customization($product->allows_customization, $customization);
            $signature = hash('sha256', $text ?? '');
            $cart = $this->activeCart($visitor->id, true, $days);
            if ($cart === null) {
                $id = $db->table('carts')->insertGetId([
                    'uuid' => (string) Str::uuid(), 'visitor_id' => $visitor->id, 'status' => 1,
                    'last_activity_at' => $now, 'expires_at' => $this->lifetime->deadline($now, $days),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            } else {
                $id = $cart->id;
            }
            $line = $db->table('cart_items')->where('cart_id', $id)->where('variant_id', $variant->id)
                ->whereNull('sales_page_id')->where('customization_signature', $signature)->first();
            if ($line !== null) {
                $next = (int) $line->quantity + $quantity;
                $this->quantity($next);
                $db->table('cart_items')->where('id', $line->id)->update(['quantity' => $next, 'updated_at' => $now]);
            } else {
                $db->table('cart_items')->insert([
                    'uuid' => (string) Str::uuid(), 'cart_id' => $id, 'product_id' => $product->id,
                    'variant_id' => $variant->id, 'sales_page_id' => null, 'quantity' => $quantity,
                    'customization_text' => $text, 'customization_signature' => $signature,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            $this->touch($id, $days);
        }, 3);

        return $token;
    }

    private function quantity(int $quantity): void
    {
        if ($quantity < 1 || $quantity > 2147483647) {
            throw ValidationException::withMessages(['quantity' => 'Quantité invalide.']);
        }
    }

    private function customization(bool $allowed, ?string $text): ?string
    {
        $text = trim($text ?? '');
        if (($allowed && $text === '') || (! $allowed && $text !== '') || mb_strlen($text) > 4000) {
            throw ValidationException::withMessages(['customization' => 'Instructions de personnalisation invalides.']);
        }

        return $text === '' ? null : $text;
    }

    private function activeCart(int $visitorId, bool $lock = false, ?int $days = null): ?object
    {
        $db = $this->db();
        $query = $db->table('carts')->where('visitor_id', $visitorId)->where('status', 1)->orderByDesc('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        $cart = $query->first();
        if ($cart === null) {
            return null;
        }

        $now = now();
        if (CarbonImmutable::parse($cart->expires_at)->lessThanOrEqualTo($now)) {
            if ($lock) {
                $db->table('carts')->where('id', $cart->id)->where('status', 1)->where('expires_at', '<=', $now)
                    ->update(['status' => 3, 'updated_at' => $now]);
            }

            return null;
        }

        // Reconcile still-active carts created with the former global TTL.
        $expires = $this->lifetime->deadline(
            CarbonImmutable::parse($cart->last_activity_at),
            $days ?? $this->lifetime->days(),
        );
        if ($expires->toDateTimeString() !== $cart->expires_at) {
            $updated = $this->db()->table('carts')->where('id', $cart->id)
                ->where('last_activity_at', $cart->last_activity_at)->where('expires_at', $cart->expires_at)
                ->update(['expires_at' => $expires, 'updated_at' => now()]);
            if ($updated === 0) {
                return null; // A concurrent change won; never overwrite it.
            }
            $cart->expires_at = $expires->toDateTimeString();
            if ($expires->greaterThan(now())) {
                $this->db()->table('visitors')->where('id', $visitorId)->where('expires_at', '<', $expires)
                    ->update(['expires_at' => $expires, 'updated_at' => now()]);
            }
        }
        if ($expires->lessThanOrEqualTo(now())) {
            return null;
        }

        return $cart;
    }

    private function visitorId(?string $token, bool $lock = false): ?int
    {
        $hash = $this->tokenHash($token);
        if ($hash === null) {
            return null;
        }
        $query = $this->db()->table('visitors')->where('token_hash', $hash)->where('expires_at', '>', now());
        if ($lock) {
            $query->lockForUpdate();
        }
        $id = $query->value('id');

        return $id === null ? null : (int) $id;
    }

    /** Lock the visitor and cart using the same order as cart mutations. */
    public function lockForCheckout(?string $token): ?object
    {
        $db = $this->db();
        if ($db->transactionLevel() < 1) {
            throw new \LogicException('Le panier exige une transaction de commande.');
        }
        $days = $this->lifetime->days(true);
        $visitorId = $this->visitorId($token, true);

        return $visitorId === null ? null : $this->activeCart($visitorId, true, $days);
    }

    private function touch(int $id, int $days): void
    {
        $now = now();
        $this->db()->table('carts')->where('id', $id)->update([
            'last_activity_at' => $now, 'expires_at' => $this->lifetime->deadline($now, $days), 'updated_at' => $now,
        ]);
    }

    public function change(?string $token, string $lineUuid, ?int $quantity): void
    {
        if ($quantity !== null) {
            $this->quantity($quantity);
        }
        $db = $this->db();
        $db->transaction(function () use ($db, $token, $lineUuid, $quantity): void {
            $days = $this->lifetime->days(true);
            $visitorId = $this->visitorId($token, true);
            abort_if($visitorId === null, 404);
            $cart = $this->activeCart($visitorId, true, $days);
            abort_if($cart === null, 404);
            $query = $db->table('cart_items')->where('cart_id', $cart->id)->where('uuid', $lineUuid);
            abort_if($query->first() === null, 404);
            if ($quantity === null) {
                $query->delete();
            } else {
                $query->update(['quantity' => $quantity, 'updated_at' => now()]);
            }
            $now = now();
            $identityExpires = $this->lifetime->identityDeadline($now, $days);
            $db->table('visitors')->where('id', $visitorId)->update(['last_visited_at' => $now, 'updated_at' => $now]);
            $db->table('visitors')->where('id', $visitorId)->where('expires_at', '<', $identityExpires)
                ->update(['expires_at' => $identityExpires]);
            $this->touch($cart->id, $days);
        }, 3);
    }

    /** Prices are calculated from the current public catalog. */
    public function read(?string $token): array
    {
        $db = $this->db();
        $visitorId = $this->visitorId($token);
        $cart = $visitorId === null ? null : $this->activeCart($visitorId);
        $lines = [];
        $total = BigDecimal::zero();
        if ($cart !== null) {
            $rows = $db->table('cart_items')->where('cart_id', $cart->id)->orderBy('id')->get();
            $images = $this->catalog->cartImages($rows->pluck('product_id')->all());
            foreach ($rows as $row) {
                $product = $this->catalog->visibleProducts()->where('id', $row->product_id)->first();
                $variant = $product?->variants()->where('id', $row->variant_id)->where('is_active', true)->first();
                $quote = $variant === null ? null : $this->catalog->quote($product->uuid, $variant->uuid, (int) $row->quantity);
                if ($quote !== null) {
                    $total = $total->plus($quote['subtotal']);
                }
                $lines[] = [
                    'uuid' => $row->uuid, 'name' => $product?->name ?? 'Produit indisponible',
                    'variant' => $variant?->label, 'quantity' => (int) $row->quantity,
                    'customization' => $row->customization_text, 'quote' => $quote,
                    'image' => $product !== null ? ($images[$product->id] ?? null) : null,
                    'url' => $product !== null ? route('tenant.storefront.product', $product->uuid, absolute: false) : null,
                ];
            }
        }

        return ['lines' => $lines, 'total' => (string) $total->toScale(2), 'expires_at' => $cart?->expires_at];
    }
}

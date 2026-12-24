<?php

namespace App\Services\Tenant\Storefront;

use App\Models\Tenant\Shop\Shop;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;

/** The shop setting is authoritative. Expiration is measured from the last cart change. */
final class GuestCartLifetime
{
    public function days(bool $lock = false): int
    {
        abort_unless(tenancy()->initialized, 403);
        $query = Shop::query()->where('singleton', 1);
        if ($lock) {
            $query->sharedLock();
        }
        $shop = $query->sole();
        abort_unless($shop->tenant_uuid === tenant()->uuid, 403);

        $days = (int) $shop->cart_lifetime_days;
        $this->deadline(now(), $days);

        return $days;
    }

    public function deadline(DateTimeInterface $activity, int $days): CarbonImmutable
    {
        // MySQL DATETIME cannot represent dates after year 9999.
        if ($days < 1 || $days > 3652058) {
            throw ValidationException::withMessages(['cart_lifetime_days' => 'Durée de panier hors limites.']);
        }
        $deadline = CarbonImmutable::instance($activity)->addDays($days);
        if ($deadline->year > 9999) {
            throw ValidationException::withMessages(['cart_lifetime_days' => 'Date d’expiration hors limites.']);
        }

        return $deadline;
    }

    /** Identity may outlive the cart. It must never be the shorter expiry. */
    public function identityDeadline(DateTimeInterface $activity, int $days): CarbonImmutable
    {
        return $this->deadline($activity, max(1, (int) config('guest_cart.visitor_retention_days', 30), $days));
    }

    /**
     * Called in the shop profile transaction with the shop row exclusively locked.
     * Only still-active carts are adjusted. Previously expired carts are never revived.
     */
    public function rebaseActiveCarts(Connection $db, int $days): void
    {
        $now = now()->toImmutable();
        $this->deadline($now, $days);
        $db->table('carts')->where('status', 1)->where('expires_at', '>', $now)
            ->chunkById(200, function ($carts) use ($db, $days, $now): void {
                foreach ($carts as $cart) {
                    $expires = $this->deadline(CarbonImmutable::parse($cart->last_activity_at), $days);
                    $db->table('carts')->where('id', $cart->id)->update([
                        'expires_at' => $expires, 'updated_at' => $now,
                    ]);
                    if ($expires->greaterThan($now)) {
                        $db->table('visitors')->where('id', $cart->visitor_id)->where('expires_at', '<', $expires)
                            ->update(['expires_at' => $expires, 'updated_at' => $now]);
                    }
                }
            });
    }
}

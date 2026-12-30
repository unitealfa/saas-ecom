<?php

namespace App\Services\Tenant\Orders;

use App\Enums\Tenant\Products\PublicationStatusEnum;
use App\Enums\Tenant\Storefront\ContentPageKindEnum;
use App\Models\Tenant\Customers\Customer;
use App\Models\Tenant\Orders\Order;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductPromotion;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Storefront\ContentPage;
use App\Services\Central\Geography\GeographyCatalog;
use App\Services\Tenant\Products\PromotionPrice;
use App\Services\Tenant\Storefront\GuestCart;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CartCheckout
{
    public const string NOTICE = 'Vos coordonnées sont utilisées par cette boutique pour traiter et livrer votre commande.';

    public const string NOTICE_VERSION = 'checkout-v1';

    public function __construct(private readonly GuestCart $cart, private readonly GeographyCatalog $geography,
        private readonly PromotionPrice $prices, private readonly OrderStockReservation $stock) {}

    /** @param array<string, mixed> $review */
    public function submit(?Customer $customer, ?string $token, array $review, bool $termsAccepted, bool $noticeAcknowledged): string
    {
        abort_unless(tenancy()->initialized, 403);
        if (! $termsAccepted || ! $noticeAcknowledged
            || ($review['tenant'] ?? null) !== (string) tenant()->getTenantKey()
            || ($review['customer'] ?? null) !== $customer?->uuid || ($review['expires_at'] ?? 0) < now()->timestamp
            || ! is_string($review['key'] ?? null) || ! Str::isUuid($review['key'])
            || ! is_string($review['notice_hash'] ?? null) || ! hash_equals(hash('sha256', self::NOTICE), $review['notice_hash'])) {
            throw ValidationException::withMessages(['order' => 'La préparation a expiré. Vérifiez à nouveau votre commande.']);
        }
        $db = DB::connection('tenant');

        return $db->transaction(function () use ($db, $customer, $token, $review): string {
            $shop = Shop::where('singleton', 1)->sharedLock()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            if ($shop->checkout_requires_account && $customer === null) {
                throw ValidationException::withMessages(['order' => 'Connectez-vous pour passer commande.']);
            }
            if ($customer !== null) {
                $customer = Customer::whereKey($customer->id)->where('uuid', $customer->uuid)->lockForUpdate()->firstOrFail();
            }
            $key = 'checkout:'.$review['key'];
            $hash = hash('sha256', json_encode($review, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $prior = $db->table('orders')->where('submission_key', $key)->lockForUpdate()->first();
            if ($prior !== null) {
                abort_unless(($prior->customer_id === null ? null : (int) $prior->customer_id) === ($customer === null ? null : (int) $customer->id) && hash_equals($prior->submission_hash, $hash), 409);

                return $prior->uuid;
            }
            $cart = $this->cart->lockForCheckout($token);
            if ($cart === null) {
                throw ValidationException::withMessages(['order' => 'Votre panier a expiré ou a déjà été commandé.']);
            }
            $rows = $db->table('cart_items')->where('cart_id', $cart->id)->orderBy('id')->lockForUpdate()->get();
            if ($rows->isEmpty() || $rows->count() !== count($review['lines'])) {
                throw ValidationException::withMessages(['order' => 'Votre panier a changé. Vérifiez votre commande.']);
            }
            $products = Product::whereIn('id', $rows->pluck('product_id')->unique())->orderBy('uuid')->lockForUpdate()->get()->keyBy('id');
            $variants = ProductVariant::whereIn('id', $rows->pluck('variant_id')->unique())->orderBy('uuid')->lockForUpdate()->get()->keyBy('id');
            $terms = ContentPage::where('page_kind', ContentPageKindEnum::CONTENT)->where('type', 'sales-terms')
                ->where('is_published', true)->whereNotNull('published_at')->where('published_at', '<=', now())->lockForUpdate()->first();
            $termsText = trim((string) ($terms?->content['text'] ?? ''));
            if ($termsText === '' || ! hash_equals($review['terms_hash'], hash('sha256', $termsText))) {
                throw ValidationException::withMessages(['order' => 'Les conditions de vente ont changé. Vérifiez-les à nouveau.']);
            }
            $data = $review['contact'];
            if (! $this->geography->belongsTo($data['municipality_uuid'], $data['province_uuid'])) {
                throw ValidationException::withMessages(['order' => 'La zone de livraison n’est plus disponible.']);
            }
            if (($review['shipping'] ?? null) !== null || ($review['total'] ?? null) !== null) {
                throw ValidationException::withMessages(['order' => 'La livraison sera confirmée par la boutique après votre commande.']);
            }
            $expected = collect($review['lines'])->keyBy('uuid');
            $subtotal = BigDecimal::zero();
            $catalogTotal = BigDecimal::zero();
            $items = [];
            foreach ($rows as $row) {
                $product = $products->get($row->product_id);
                $variant = $variants->get($row->variant_id);
                $old = $expected->get($row->uuid);
                if ($product === null || $variant === null || (int) $variant->product_id !== (int) $product->id
                    || $product->status !== PublicationStatusEnum::PUBLISHED || $product->quota_disabled_at !== null
                    || ! $variant->is_active || ! is_array($old) || (int) $row->quantity !== (int) $old['quantity']
                    || $product->name !== ($old['name'] ?? null) || $variant->label !== ($old['variant'] ?? null)
                    || $variant->uuid !== ($old['quote']['variant_uuid'] ?? null)
                    || (string) ($row->customization_text ?? '') !== (string) ($old['customization'] ?? '')
                    || ($product->allows_customization && trim((string) $row->customization_text) === '')
                    || (! $product->allows_customization && trim((string) $row->customization_text) !== '')) {
                    throw ValidationException::withMessages(['order' => 'Un article a changé. Vérifiez votre panier.']);
                }
                $category = $db->table('categories')->where('id', $product->category_id)->where('record_type', 1)
                    ->where('is_active', true)->whereNull('deleted_at')->sharedLock()->first();
                if ($category === null) {
                    throw ValidationException::withMessages(['order' => 'Un article n’est plus disponible.']);
                }
                $promotions = ProductPromotion::where('product_id', $product->id)->where('is_active', true)
                    ->where(fn ($query) => $query->whereNull('started_at')->orWhere('started_at', '<=', now()))
                    ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', now()))->lockForUpdate()->get();
                $calculated = $this->prices->calculate($variant->sale_price, $variant->id, (int) $row->quantity, $promotions);
                if (! BigDecimal::of($calculated['price'])->isEqualTo($old['quote']['price'])
                    || ! BigDecimal::of($variant->sale_price)->isEqualTo($old['quote']['base_price'])) {
                    throw ValidationException::withMessages(['order' => 'Un prix a changé. Vérifiez votre panier.']);
                }
                $lineTotal = BigDecimal::of($calculated['price'])->multipliedBy((int) $row->quantity)->toScale(2);
                if ($lineTotal->isGreaterThan('999999999999.99')) {
                    throw ValidationException::withMessages(['order' => 'Le montant d’un article dépasse la limite autorisée.']);
                }
                $options = $db->table('variant_option_values as v')->join('product_options as axis', 'axis.id', '=', 'v.option_id')
                    ->join('product_options as value', 'value.id', '=', 'v.value_id')->where('v.variant_id', $variant->id)
                    ->whereNull('axis.deleted_at')->whereNull('value.deleted_at')
                    ->orderBy('axis.position')->orderBy('axis.id')->lockForUpdate()
                    ->get(['axis.uuid as option_uuid', 'axis.name as option', 'value.uuid as value_uuid', 'value.name as value'])->all();
                $axes = $db->table('product_options')->where('product_id', $product->id)->where('record_type', 1)
                    ->whereNull('deleted_at')->lockForUpdate()->count();
                if (count($options) !== $axes) {
                    throw ValidationException::withMessages(['order' => 'Les options d’un article ont changé. Vérifiez votre panier.']);
                }
                $subtotal = $subtotal->plus($lineTotal);
                $catalogTotal = $catalogTotal->plus(BigDecimal::of($variant->sale_price)->multipliedBy((int) $row->quantity));
                $items[] = ['row' => $row, 'product' => $product, 'variant' => $variant,
                    'price' => $calculated['price'], 'promotion' => $calculated['promotion'], 'total' => (string) $lineTotal,
                    'options' => $options];
            }
            if ($subtotal->isGreaterThan('999999999999.99') || $catalogTotal->isGreaterThan('999999999999.99')) {
                throw ValidationException::withMessages(['order' => 'Le total du panier dépasse la limite autorisée.']);
            }
            $areas = $this->geography->shopAddressOptions();
            $province = collect($areas['provinces'])->firstWhere('uuid', $data['province_uuid']);
            $municipality = collect($areas['municipalities'][$data['province_uuid']] ?? [])->firstWhere('uuid', $data['municipality_uuid']);
            if ($province === null || $municipality === null) {
                throw ValidationException::withMessages(['order' => 'La zone de livraison n’est plus disponible.']);
            }
            $deliveryMode = (int) ($data['delivery_mode'] ?? 0);
            if (! in_array($deliveryMode, [1, 2], true)) {
                throw ValidationException::withMessages(['delivery_mode' => 'Choisissez un mode de livraison.']);
            }
            $address = $deliveryMode === 1 ? trim((string) ($data['address'] ?? '')) : null;
            if ($deliveryMode === 1 && $address === '') {
                throw ValidationException::withMessages(['address' => 'Saisissez une adresse de livraison à domicile.']);
            }
            $owner = tenant()->owner;
            abort_if($owner === null, 403);
            $now = now();
            $duplicateFingerprint = $this->duplicateFingerprint($data, $items);
            $similarOrderUuid = $this->recentMatchingOrder($db, $duplicateFingerprint, $now);
            $uuid = (string) Str::uuid();
            $orderId = $db->table('orders')->insertGetId(['uuid' => $uuid, 'customer_id' => $customer?->id,
                'visitor_id' => $cart->visitor_id, 'cart_id' => $cart->id, 'number' => strtoupper(str_replace('-', '', $uuid)),
                'data_policy_version' => self::NOTICE_VERSION, 'data_notice_acknowledged_at' => $now,
                'notice_text_hash' => hash('sha256', self::NOTICE), 'order_type' => 1, 'channel' => 1,
                'commercial_status' => 1, 'submission_key' => $key, 'submission_hash' => $hash,
                'lock_version' => 1, 'retention_hold' => false, 'created_at' => $now, 'updated_at' => $now]);
            $seller = ['format_version' => 1, 'owner_uuid' => $owner->uuid, 'legal_profile_version' => $owner->legal_profile_version,
                'first_name' => $owner->first_name, 'last_name' => $owner->last_name, 'trade_name' => $shop->shop_name,
                'legal_form' => $owner->legal_form, 'activity_nature' => $owner->activity_nature, 'nif' => $owner->nif,
                'nis' => $owner->nis, 'registration_number' => $owner->registration_number, 'artisan_card_number' => $owner->artisan_card_number,
                'legal_address' => $owner->legal_address, 'country_code' => $owner->country?->code, 'phone' => $owner->phone,
                'email' => $owner->email, 'share_capital' => $owner->share_capital];
            $revisionId = $db->table('order_revisions')->insertGetId(['uuid' => (string) Str::uuid(), 'order_id' => $orderId,
                'province_uuid' => $data['province_uuid'], 'municipality_uuid' => $data['municipality_uuid'], 'revision_number' => 1,
                'currency' => $shop->currency, 'country_code' => 'DZ', 'legal_seller_snapshot' => json_encode($seller, JSON_THROW_ON_ERROR),
                'shipping_tax_snapshot' => '{}', 'recipient_last_name' => $data['last_name'], 'recipient_first_name' => $data['first_name'],
                'phone' => $data['phone'], 'email' => $customer?->email ?? ($data['email'] ?? null), 'address' => $address,
                'province_name' => $province['name_fr'], 'municipality_name' => $municipality['name_fr'],
                'delivery_mode' => $deliveryMode, 'pickup_point_uuid' => null,
                'pickup_point_snapshot' => null, 'carrier_uuid' => null, 'carrier_snapshot' => null,
                'catalog_subtotal' => (string) $catalogTotal->toScale(2), 'applied_subtotal' => (string) $subtotal->toScale(2),
                'customer_shipping_fee' => null, 'shipping_discount' => null, 'shipping_charge_bearer' => null,
                'merchant_shipping_amount' => null, 'order_total' => null, 'amount_to_collect' => null,
                'sales_terms_version' => $review['terms_hash'], 'sales_terms_snapshot' => json_encode(['text' => $termsText], JSON_THROW_ON_ERROR), 'created_at' => $now]);
            foreach ($items as $item) {
                $promotion = $item['promotion'];
                $db->table('order_items')->insert(['uuid' => (string) Str::uuid(), 'revision_id' => $revisionId,
                    'variant_id' => $item['variant']->id, 'product_id' => $item['product']->id, 'sales_page_id' => $item['row']->sales_page_id,
                    'promotion_id' => $promotion?->id, 'product_name' => $item['product']->name, 'variant_name' => $item['variant']->label,
                    'sku' => $item['variant']->sku, 'options_snapshot' => json_encode($item['options'], JSON_THROW_ON_ERROR),
                    'customization_text' => $item['row']->customization_text,
                    'quantity' => $item['row']->quantity, 'catalog_unit_price' => $item['variant']->sale_price,
                    'applied_unit_price' => $item['price'], 'is_price_overridden' => false, 'price_origin' => $promotion ? 2 : 1,
                    'promotion_snapshot' => $promotion ? json_encode(['name' => $promotion->name, 'type' => $promotion->discount_type, 'value' => $promotion->value], JSON_THROW_ON_ERROR) : null,
                    'unit_cost_snapshot' => $item['variant']->unit_cost, 'line_total' => $item['total'], 'tax_snapshot' => '{}', 'created_at' => $now]);
            }
            $db->table('orders')->where('id', $orderId)->update(['current_revision_id' => $revisionId]);
            $this->stock->reserve($orderId, $revisionId);
            $db->table('sales_terms_acceptances')->insert(['uuid' => (string) Str::uuid(), 'order_id' => $orderId, 'revision_id' => $revisionId,
                'operation_key' => 'terms:'.$uuid, 'sales_terms_version' => $review['terms_hash'], 'terms_hash' => $review['terms_hash'],
                'accepted_at' => $now, 'acceptance_mode' => 1, 'created_at' => $now]);
            $db->table('carts')->where('id', $cart->id)->update(['status' => 2, 'converted_at' => $now, 'updated_at' => $now]);
            $db->table('order_history')->insert(['uuid' => (string) Str::uuid(), 'order_id' => $orderId,
                'next_revision_id' => $revisionId, 'action' => 'submitted',
                'changes' => json_encode(['duplicate_fingerprint' => $duplicateFingerprint], JSON_THROW_ON_ERROR), 'new_status' => 1,
                'correlation_id' => (string) Str::uuid(), 'origin' => 1, 'created_at' => $now]);
            if ($similarOrderUuid !== null) {
                $db->table('order_history')->insert(['uuid' => (string) Str::uuid(), 'order_id' => $orderId,
                    'action' => 'possible_duplicate',
                    'changes' => json_encode(['reason' => 'recent_matching_checkout', 'related_order_uuid' => $similarOrderUuid], JSON_THROW_ON_ERROR),
                    'note' => 'Une commande identique a été reçue récemment dans cette boutique. Vérifiez qu’il ne s’agit pas d’un doublon.',
                    'correlation_id' => (string) Str::uuid(), 'origin' => 1, 'created_at' => $now]);
            }
            $activity = activity();
            if ($customer !== null) {
                $activity->causedBy($customer);
            } else {
                $activity->causedByAnonymous();
            }
            $activity->performedOn(Order::query()->findOrFail($orderId))
                ->event('order.submitted')->withProperties(['order_uuid' => $uuid])->log('Commande reçue et stock réservé.');

            return $uuid;
        }, 3);
    }

    /** @param array<string, mixed> $contact @param list<array{row:object,product:Product,variant:ProductVariant,price:string,promotion:?ProductPromotion,total:string,options:array}> $items */
    private function duplicateFingerprint(array $contact, array $items): string
    {
        $lines = array_map(static fn (array $item): array => [
            'product' => $item['product']->uuid,
            'variant' => $item['variant']->uuid,
            'quantity' => (int) $item['row']->quantity,
            'customization' => trim((string) ($item['row']->customization_text ?? '')),
        ], $items);
        usort($lines, static fn (array $left, array $right): int => [$left['product'], $left['variant'], $left['quantity']]
            <=> [$right['product'], $right['variant'], $right['quantity']]);

        $payload = [
            'contact' => [
                'first_name' => mb_strtolower(trim((string) ($contact['first_name'] ?? ''))),
                'last_name' => mb_strtolower(trim((string) ($contact['last_name'] ?? ''))),
                'phone' => preg_replace('/[^0-9+]/', '', (string) ($contact['phone'] ?? '')),
                'email' => mb_strtolower(trim((string) ($contact['email'] ?? ''))),
                'province_uuid' => $contact['province_uuid'] ?? null,
                'municipality_uuid' => $contact['municipality_uuid'] ?? null,
                'delivery_mode' => (int) ($contact['delivery_mode'] ?? 0),
                'address' => mb_strtolower(trim((string) ($contact['address'] ?? ''))),
            ],
            'lines' => $lines,
        ];

        return hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), (string) config('app.key'));
    }

    private function recentMatchingOrder(Connection $db, string $fingerprint, CarbonInterface $now): ?string
    {
        $cutoff = (clone $now)->subMinutes(15);
        $orderUuid = $db->table('order_history as history')->join('orders', 'orders.id', '=', 'history.order_id')
            ->where('history.action', 'submitted')->where('history.created_at', '>=', $cutoff)
            ->where('orders.data_policy_version', self::NOTICE_VERSION)
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(history.changes, '$.duplicate_fingerprint')) = ?", [$fingerprint])
            ->orderByDesc('history.id')->value('orders.uuid');

        return is_string($orderUuid) ? $orderUuid : null;
    }
}

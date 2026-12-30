<?php

namespace App\Http\Controllers\Tenant\Admin\Orders;

use App\Enums\Tenant\Products\PublicationStatusEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Orders\AssignPrivateCourierRequest;
use App\Http\Requests\Tenant\Orders\CancelOrderRequest;
use App\Http\Requests\Tenant\Orders\ChangeOrderPriceRequest;
use App\Http\Requests\Tenant\Orders\ChangeOrderQuantityRequest;
use App\Http\Requests\Tenant\Orders\ChangeOrderVariantRequest;
use App\Http\Requests\Tenant\Orders\ConfirmOrderRequest;
use App\Http\Requests\Tenant\Orders\DefineOrderDeliveryRequest;
use App\Http\Requests\Tenant\Orders\MerchantShipmentActionRequest;
use App\Http\Requests\Tenant\Orders\ReplaceOrderProductRequest;
use App\Models\Tenant\Orders\Order;
use App\Models\Tenant\Shop\Shop;
use App\Services\Central\Shipping\PickupPointCatalog;
use App\Services\Tenant\Orders\OrderCancellation;
use App\Services\Tenant\Orders\OrderConfirmation;
use App\Services\Tenant\Orders\OrderVariantChange;
use App\Services\Tenant\Orders\PrivateCourierDelivery;
use App\Services\Tenant\Shipping\CustomerShippingRates;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

final class OrderController extends Controller
{
    private function orders(): Builder
    {
        return DB::connection('tenant')->table('orders as o')
            ->leftJoin('order_revisions as r', function ($join): void {
                $join->on('r.id', '=', 'o.current_revision_id')->on('r.order_id', '=', 'o.id');
            })
            ->leftJoin('shipments as s', 's.order_id', '=', 'o.id')
            ->leftJoin('shipping_providers as delivery_provider', 'delivery_provider.id', '=', 's.provider_id')
            ->leftJoin('users as delivery_user', 'delivery_user.id', '=', 'delivery_provider.user_id')
            ->select([
                'o.id', 'o.uuid', 'o.number', 'o.order_type', 'o.channel', 'o.commercial_status',
                'o.cancelled_at', 'o.cancellation_reason', 'o.lock_version', 'o.created_at', 'o.validated_at',
                'o.data_policy_version', 'o.current_revision_id', 'o.confirmed_revision_id',
                'r.recipient_first_name', 'r.recipient_last_name', 'r.phone', 'r.secondary_phone', 'r.email',
                'r.address', 'r.province_name', 'r.municipality_name', 'r.postal_code', 'r.delivery_mode',
                'r.carrier_uuid', 'r.carrier_snapshot', 'r.applied_subtotal', 'r.customer_shipping_fee',
                'r.order_total', 'r.currency',
                's.status as shipment_status',
            ])->selectRaw("CASE WHEN delivery_provider.type IN (2, 3) AND delivery_user.id IS NOT NULL
                THEN TRIM(CONCAT(COALESCE(delivery_user.first_name, ''), ' ', COALESCE(delivery_user.last_name, '')))
                ELSE delivery_provider.name END as shipment_provider_name")
            ->selectRaw("EXISTS (SELECT 1 FROM order_history AS risk WHERE risk.order_id = o.id AND risk.action = 'possible_duplicate') AS has_possible_duplicate");
    }

    public function index(Request $request): Response
    {
        Gate::forUser($request->user('tenant'))->authorize('viewAny', Order::class);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'integer', 'in:1,2,5'],
            'shipment_status' => ['nullable', 'integer', 'between:1,11'],
            'delivery_mode' => ['nullable', 'integer', 'in:1,2'],
            'provider_uuid' => ['nullable', 'uuid'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $search = trim($filters['q'] ?? '');
        $query = $this->orders();
        if ($search !== '') {
            $pattern = '%'.$search.'%';
            $query->where(function (Builder $builder) use ($pattern): void {
                $builder->where('o.number', 'like', $pattern)
                    ->orWhere('r.recipient_first_name', 'like', $pattern)
                    ->orWhere('r.recipient_last_name', 'like', $pattern)
                    ->orWhere('r.phone', 'like', $pattern);
            });
        }
        if (isset($filters['status'])) {
            $query->where('o.commercial_status', $filters['status']);
        }
        if (isset($filters['shipment_status'])) {
            $query->where('s.status', $filters['shipment_status']);
        }
        if (isset($filters['delivery_mode'])) {
            $query->where('r.delivery_mode', $filters['delivery_mode']);
        }
        if (isset($filters['provider_uuid'])) {
            $query->where('delivery_provider.uuid', $filters['provider_uuid']);
        }

        $orders = $query->orderByDesc('o.id')->paginate(20)->appends(array_filter(
            ['q' => $search, 'status' => $filters['status'] ?? null,
                'shipment_status' => $filters['shipment_status'] ?? null,
                'delivery_mode' => $filters['delivery_mode'] ?? null,
                'provider_uuid' => $filters['provider_uuid'] ?? null],
            fn ($value) => $value !== null && $value !== '',
        ));
        $providerOptions = DB::connection('tenant')->table('shipping_providers as p')
            ->leftJoin('users as u', 'u.id', '=', 'p.user_id')
            ->select('p.uuid', 'p.type')
            ->selectRaw("CASE WHEN p.type IN (2, 3) AND u.id IS NOT NULL
                THEN TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')))
                ELSE p.name END as provider_name")
            ->orderBy('provider_name')->get();
        $shopName = Shop::sole()->shop_name;
        $actor = $request->user('tenant');
        $canCancel = Gate::forUser($actor)->allows('cancel', Order::class);
        $canConfirm = Gate::forUser($actor)->allows('confirm', Order::class);

        return response()->view('tenant.pages.admin.orders.index', compact(
            'orders', 'shopName', 'search', 'filters', 'providerOptions', 'canCancel', 'canConfirm',
        ))
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $order, PickupPointCatalog $pickupPoints,
        CustomerShippingRates $shippingRates): Response
    {
        $actor = $request->user('tenant');
        Gate::forUser($actor)->authorize('viewAny', Order::class);

        $input = $request->validate(['revision' => ['nullable', 'uuid']]);
        $record = $this->orders()->where('o.uuid', $order)->first();
        abort_if($record === null, 404);

        $db = DB::connection('tenant');
        $revisions = $db->table('order_revisions')->where('order_id', $record->id)
            ->orderByDesc('revision_number')->get(['id', 'uuid', 'revision_number', 'created_at']);
        $revision = $revisions->first(fn ($candidate) => isset($input['revision'])
            ? $candidate->uuid === $input['revision']
            : (int) $candidate->id === (int) $record->current_revision_id);
        abort_if(isset($input['revision']) && $revision === null, 404);

        $snapshot = $revision === null ? null : $db->table('order_revisions')
            ->where('order_id', $record->id)->where('id', $revision->id)->first();
        $items = $revision === null ? collect() : $db->table('order_items as i')
            ->leftJoin('product_variants as v', 'v.id', '=', 'i.variant_id')
            ->where('i.revision_id', $revision->id)->orderBy('i.id')->get([
                'i.uuid', 'i.product_id', 'i.variant_id', 'v.uuid as variant_uuid', 'i.product_name', 'i.variant_name', 'i.sku', 'i.quantity',
                'i.catalog_unit_price', 'i.applied_unit_price', 'i.is_price_overridden', 'i.price_change_reason',
                'i.line_total', 'i.customization_text', 'i.options_snapshot', 'i.reservation_status',
                'v.physical_stock', 'v.reserved_stock',
            ]);
        $history = $db->table('order_history as h')->leftJoin('users as actors', 'actors.id', '=', 'h.actor_id')
            ->where('h.order_id', $record->id)
            ->orderByDesc('h.id')->limit(50)->get([
                'h.action', 'h.note', 'h.new_status', 'h.created_at', 'actors.first_name', 'actors.last_name',
            ]);
        $hasPossibleDuplicate = $history->contains(static fn (object $entry): bool => $entry->action === 'possible_duplicate');
        $shipment = $db->table('shipments as s')->leftJoin('shipping_providers as p', 'p.id', '=', 's.provider_id')
            ->leftJoin('users as courier_user', 'courier_user.id', '=', 'p.user_id')
            ->where('s.order_id', $record->id)
            ->first([
                's.uuid', 's.provider_id', 's.status', 's.updated_at', 's.tracking', 's.merchant_reference', 's.external_reference', 's.weight_kg',
                's.is_fragile', 's.shipped_at', 's.delivered_at', 'p.uuid as provider_uuid', 'p.type as provider_type',
                DB::raw("CASE WHEN p.type IN (2, 3) AND courier_user.id IS NOT NULL
                    THEN TRIM(CONCAT(COALESCE(courier_user.first_name, ''), ' ', COALESCE(courier_user.last_name, '')))
                    ELSE p.name END as provider_name"),
            ]);
        $shipmentEvents = $shipment === null ? collect() : $db->table('shipment_events as e')
            ->leftJoin('users as actors', 'actors.id', '=', 'e.actor_id')
            ->where('e.shipment_id', $shipment->id)->orderByDesc('e.id')->limit(30)
            ->get(['e.event_type', 'e.logistics_status', 'e.reason', 'e.observed_at', 'actors.first_name', 'actors.last_name']);
        $shopName = Shop::sole()->shop_name;
        $canCancel = Gate::forUser($actor)->allows('cancel', Order::class);
        $canConfirm = Gate::forUser($actor)->allows('confirm', Order::class);
        $canUpdateVariant = Gate::forUser($actor)->allows('updateVariant', Order::class);
        $canReplaceProduct = Gate::forUser($actor)->allows('replaceProduct', Order::class);
        $canUpdateQuantity = Gate::forUser($actor)->allows('updateQuantity', Order::class);
        $canUpdatePrice = Gate::forUser($actor)->allows('updatePrice', Order::class);
        $canAssignCourier = Gate::forUser($actor)->allows('assignDelivery', Order::class);
        $canCorrectDelivery = Gate::forUser($actor)->allows('correctDelivery', Order::class);
        $shipmentState = $shipment === null ? null : app(PrivateCourierDelivery::class)->state($shipment);
        $carrierOptions = $shippingRates->enabledCarriers();
        $carrierSnapshot = is_string($snapshot?->carrier_snapshot ?? null)
            ? json_decode($snapshot->carrier_snapshot, true)
            : null;
        $deliverySource = is_array($carrierSnapshot) && ($carrierSnapshot['type'] ?? null) === 'shop_delivery'
            ? 'shop'
            : ((is_array($carrierSnapshot) && ($carrierSnapshot['type'] ?? null) === 'private_courier')
                ? 'private_courier' : 'carrier');
        $privateCouriers = ($canConfirm || $canAssignCourier) ? $db->table('shipping_providers as p')->join('users as u', 'u.id', '=', 'p.user_id')
            ->whereIn('p.type', [2, 3])->where('p.is_active', true)->whereNull('p.quota_disabled_at')->whereNull('p.deleted_at')
            ->where('u.status', 1)->where('u.membership_status', 1)->whereNotNull('u.joined_at')
            ->whereNotNull('u.email_verified_at')->whereNull('u.deleted_at')->whereNull('u.quota_disabled_at')->orderBy('p.name')
            ->get(['p.uuid', 'p.name', 'u.first_name', 'u.last_name']) : collect();
        $shopDeliveryRate = $snapshot === null ? null : $shippingRates->shopDeliveryRate(
            (string) $snapshot->province_uuid, (string) $snapshot->municipality_uuid,
        );
        $isCurrentRevision = $revision !== null && (int) $revision->id === (int) $record->current_revision_id;
        $hasShipmentInProgress = $db->table('shipments')->where('order_id', $record->id)
            ->whereIn('status', [3, 4, 5, 6, 7, 9, 10, 11])->exists();
        $canChangeVariant = $canUpdateVariant && $isCurrentRevision && ! $hasShipmentInProgress
            && $record->cancelled_at === null && (int) $record->commercial_status === 1 && $record->confirmed_revision_id === null;
        $canReplaceOrderProduct = $canReplaceProduct && $isCurrentRevision && ! $hasShipmentInProgress
            && $record->cancelled_at === null && (int) $record->commercial_status === 1 && $record->confirmed_revision_id === null;
        $canChangeQuantity = $canUpdateQuantity && $isCurrentRevision && ! $hasShipmentInProgress
            && $record->cancelled_at === null && (int) $record->commercial_status === 1 && $record->confirmed_revision_id === null;
        $canChangePrice = $canUpdatePrice && $isCurrentRevision && ! $hasShipmentInProgress
            && $record->cancelled_at === null && (int) $record->commercial_status === 1 && $record->confirmed_revision_id === null;
        $variantOptionsByProduct = $canChangeVariant && $items->isNotEmpty()
            ? $db->table('product_variants')->whereIn('product_id', $items->pluck('product_id')->unique())
                ->whereNull('deleted_at')->where('is_active', true)->orderBy('position')->orderBy('id')
                ->get(['id', 'uuid', 'product_id', 'label', 'sku', 'physical_stock', 'reserved_stock'])->groupBy('product_id')
            : collect();
        $replacementOptions = $canReplaceOrderProduct && $items->isNotEmpty()
            ? $db->table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
                ->where('v.is_active', true)->whereNull('v.deleted_at')
                ->where('p.status', PublicationStatusEnum::PUBLISHED->value)->whereNull('p.deleted_at')
                ->whereNull('p.quota_disabled_at')->orderBy('p.name')->orderBy('v.position')->orderBy('v.id')
                ->get(['p.id as product_id', 'p.name as product_name', 'v.id', 'v.uuid', 'v.label', 'v.sku',
                    'v.physical_stock', 'v.reserved_stock'])
            : collect();
        $activePickupPoints = $snapshot !== null
            ? array_values(array_filter($pickupPoints->activeOptions(), fn (array $point): bool => $point['province_uuid'] === $snapshot->province_uuid
                && ($point['municipality_uuid'] === null || $point['municipality_uuid'] === $snapshot->municipality_uuid)
                && in_array($point['carrier_uuid'], array_column($carrierOptions, 'uuid'), true)))
            : [];

        return response()->view('tenant.pages.admin.orders.show', compact(
            'record', 'revisions', 'revision', 'snapshot', 'items', 'history', 'hasPossibleDuplicate', 'shipment', 'shipmentEvents', 'shopName',
            'canCancel', 'canConfirm', 'canChangeVariant', 'variantOptionsByProduct', 'canReplaceOrderProduct', 'canChangeQuantity', 'canChangePrice',
            'canAssignCourier', 'canCorrectDelivery', 'shipmentState',
            'replacementOptions', 'isCurrentRevision', 'activePickupPoints',
            'carrierOptions', 'deliverySource', 'shopDeliveryRate', 'privateCouriers',
        ))->header('Cache-Control', 'private, no-store');
    }

    public function cancel(CancelOrderRequest $request, string $order, OrderCancellation $cancellation): Response
    {
        $cancellation->cancel(
            $request->user('tenant'),
            $order,
            (int) $request->validated('expected_version'),
            $request->validated('reason'),
        );

        return to_route('tenant.admin.orders.show', $order)->with('status', 'Commande annulée et stock libéré.');
    }

    public function confirm(ConfirmOrderRequest $request, string $order, OrderConfirmation $confirmation): Response
    {
        $confirmation->confirm(
            $request->user('tenant'),
            $order,
            (int) $request->validated('expected_version'),
            $request->validated('revision_uuid'),
        );

        return to_route('tenant.admin.orders.show', $order)->with('status', 'Commande confirmée.');
    }

    public function assignPrivateCourier(AssignPrivateCourierRequest $request, string $order,
        PrivateCourierDelivery $delivery): Response
    {
        $delivery->assign($request->user('tenant'), $order, (int) $request->validated('expected_version'),
            $request->validated('revision_uuid'), $request->validated('courier_uuid'));

        return to_route('tenant.admin.orders.show', $order)->with('status', 'Colis affecté au livreur privé.');
    }

    public function merchantShipmentAction(MerchantShipmentActionRequest $request, string $order,
        PrivateCourierDelivery $delivery): Response
    {
        $delivery->merchantTransition($request->user('tenant'), $order, $request->validated('shipment_uuid'), $request->validated());

        return to_route('tenant.admin.orders.show', $order)->with('status', 'État du colis mis à jour.');
    }

    public function defineDelivery(DefineOrderDeliveryRequest $request, string $order, OrderConfirmation $confirmation): Response
    {
        $confirmation->defineDelivery(
            $request->user('tenant'), $order, (int) $request->validated('expected_version'),
            $request->validated('revision_uuid'), $request->validated(),
        );

        return to_route('tenant.admin.orders.show', $order)->with('status', 'Livraison enregistrée. Vérifiez le total avec le client avant de confirmer la commande.');
    }

    public function changeVariant(ChangeOrderVariantRequest $request, string $order, string $item,
        OrderVariantChange $variantChange): Response
    {
        $variantChange->change(
            $request->user('tenant'), $order, (int) $request->validated('expected_version'),
            $request->validated('revision_uuid'), $item, $request->validated('variant_uuid'),
        );

        return to_route('tenant.admin.orders.show', $order)->with('status', 'Variante de l’article modifiée ; les réservations de stock ont été mises à jour.');
    }

    public function replaceProduct(ReplaceOrderProductRequest $request, string $order, string $item,
        OrderVariantChange $variantChange): Response
    {
        $variantChange->replaceProduct(
            $request->user('tenant'), $order, (int) $request->validated('expected_version'),
            $request->validated('revision_uuid'), $item, $request->validated('variant_uuid'),
        );

        return to_route('tenant.admin.orders.show', $order)->with('status', 'Produit remplacé ; les réservations de stock ont été transférées.');
    }

    public function changeQuantity(ChangeOrderQuantityRequest $request, string $order, string $item,
        OrderVariantChange $variantChange): Response
    {
        $variantChange->changeQuantity(
            $request->user('tenant'), $order, (int) $request->validated('expected_version'),
            $request->validated('revision_uuid'), $item, (int) $request->validated('quantity'),
        );

        return to_route('tenant.admin.orders.show', $order)->with('status', 'Quantité modifiée ; les réservations de stock ont été recalculées.');
    }

    public function changePrice(ChangeOrderPriceRequest $request, string $order, string $item,
        OrderVariantChange $variantChange): Response
    {
        $variantChange->changePrice(
            $request->user('tenant'), $order, (int) $request->validated('expected_version'),
            $request->validated('revision_uuid'), $item, $request->validated('unit_price'), $request->validated('reason'),
        );

        return to_route('tenant.admin.orders.show', $order)->with('status', 'Prix négocié enregistré dans une nouvelle version de la commande.');
    }
}

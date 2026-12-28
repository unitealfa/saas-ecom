<?php

namespace App\Http\Controllers\Tenant\Admin\Orders;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Orders\CancelOrderRequest;
use App\Http\Requests\Tenant\Orders\ConfirmOrderRequest;
use App\Http\Requests\Tenant\Orders\DefineOrderDeliveryRequest;
use App\Models\Tenant\Orders\Order;
use App\Models\Tenant\Shop\Shop;
use App\Services\Central\Shipping\PickupPointCatalog;
use App\Services\Tenant\Orders\OrderCancellation;
use App\Services\Tenant\Orders\OrderConfirmation;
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
            ->select([
                'o.id', 'o.uuid', 'o.number', 'o.order_type', 'o.channel', 'o.commercial_status',
                'o.cancelled_at', 'o.cancellation_reason', 'o.lock_version', 'o.created_at', 'o.validated_at',
                'o.data_policy_version', 'o.current_revision_id', 'o.confirmed_revision_id',
                'r.recipient_first_name', 'r.recipient_last_name', 'r.phone', 'r.secondary_phone', 'r.email',
                'r.address', 'r.province_name', 'r.municipality_name', 'r.postal_code', 'r.delivery_mode',
                'r.carrier_uuid', 'r.carrier_snapshot', 'r.applied_subtotal', 'r.order_total', 'r.currency',
            ]);
    }

    public function index(Request $request): Response
    {
        Gate::forUser($request->user('tenant'))->authorize('viewAny', Order::class);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'integer', 'in:1,2,5'],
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

        $orders = $query->orderByDesc('o.id')->paginate(20)->appends(array_filter(
            ['q' => $search, 'status' => $filters['status'] ?? null],
            fn ($value) => $value !== null && $value !== '',
        ));
        $shopName = Shop::sole()->shop_name;

        return response()->view('tenant.pages.admin.orders.index', compact('orders', 'shopName', 'search', 'filters'))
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
        $items = $revision === null ? collect() : $db->table('order_items')
            ->where('revision_id', $revision->id)->orderBy('id')->get([
                'product_name', 'variant_name', 'sku', 'quantity', 'applied_unit_price', 'line_total',
                'customization_text', 'options_snapshot', 'reservation_status',
            ]);
        $history = $db->table('order_history')->where('order_id', $record->id)
            ->orderByDesc('id')->limit(50)->get(['action', 'note', 'new_status', 'created_at']);
        $shipment = $db->table('shipments as s')->leftJoin('shipping_providers as p', 'p.id', '=', 's.provider_id')
            ->where('s.order_id', $record->id)
            ->first([
                's.status', 's.tracking', 's.merchant_reference', 's.external_reference', 's.weight_kg',
                's.is_fragile', 's.shipped_at', 's.delivered_at', 'p.name as provider_name',
            ]);
        $shopName = Shop::sole()->shop_name;
        $canCancel = Gate::forUser($actor)->allows('cancel', Order::class);
        $canConfirm = Gate::forUser($actor)->allows('confirm', Order::class);
        $carrierOptions = $shippingRates->enabledCarriers();
        $carrierSnapshot = is_string($snapshot?->carrier_snapshot ?? null)
            ? json_decode($snapshot->carrier_snapshot, true)
            : null;
        $deliverySource = is_array($carrierSnapshot) && ($carrierSnapshot['type'] ?? null) === 'shop_delivery'
            ? 'shop'
            : 'carrier';
        $shopDeliveryRate = $snapshot === null ? null : $shippingRates->shopDeliveryRate(
            (string) $snapshot->province_uuid, (string) $snapshot->municipality_uuid,
        );
        $isCurrentRevision = $revision !== null && (int) $revision->id === (int) $record->current_revision_id;
        $activePickupPoints = $snapshot !== null && $snapshot->order_total === null
            ? array_values(array_filter($pickupPoints->activeOptions(), fn (array $point): bool => $point['province_uuid'] === $snapshot->province_uuid
                && ($point['municipality_uuid'] === null || $point['municipality_uuid'] === $snapshot->municipality_uuid)
                && in_array($point['carrier_uuid'], array_column($carrierOptions, 'uuid'), true)))
            : [];

        return response()->view('tenant.pages.admin.orders.show', compact(
            'record', 'revisions', 'revision', 'snapshot', 'items', 'history', 'shipment', 'shopName',
            'canCancel', 'canConfirm', 'isCurrentRevision', 'activePickupPoints',
            'carrierOptions', 'deliverySource', 'shopDeliveryRate',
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

    public function defineDelivery(DefineOrderDeliveryRequest $request, string $order, OrderConfirmation $confirmation): Response
    {
        $confirmation->defineDelivery(
            $request->user('tenant'), $order, (int) $request->validated('expected_version'),
            $request->validated('revision_uuid'), $request->validated(),
        );

        return to_route('tenant.admin.orders.show', $order)->with('status', 'Livraison enregistrée. Vérifiez le total avec le client avant de confirmer la commande.');
    }
}

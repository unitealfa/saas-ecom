<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Orders\CourierShipmentTransitionRequest;
use App\Models\Tenant\Shipping\ShippingProvider;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Orders\PrivateCourierDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class CourierWorkspaceController extends Controller
{
    public function index(Request $request): Response
    {
        $actor = $request->user('tenant');
        abort_unless($actor instanceof User, 403);
        abort_unless(TenantAccess::allows($actor, 'shop.courier.workspace'), 403);
        $provider = ShippingProvider::query()->where('user_id', $actor->id)->whereIn('type', [2, 3])
            ->where('is_active', true)->whereNull('quota_disabled_at')->firstOrFail();
        $shipments = DB::connection('tenant')->table('shipments as s')
            ->join('orders as o', 'o.id', '=', 's.order_id')
            ->join('order_revisions as r', 'r.id', '=', 's.shipped_revision_id')
            ->where('s.provider_id', $provider->id)->orderByDesc('s.updated_at')
            ->paginate(20, ['s.uuid', 's.status', 's.updated_at', 'o.number', 'r.recipient_first_name',
                'r.recipient_last_name', 'r.municipality_name', 'r.province_name', 'r.amount_to_collect']);

        $courierName = trim(($provider->user?->first_name ?? '').' '.($provider->user?->last_name ?? '')) ?: $provider->name;

        return response()->view('tenant.pages.courier.index', compact('shipments', 'provider', 'courierName'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $shipment, PrivateCourierDelivery $delivery): Response
    {
        $actor = $request->user('tenant');
        abort_unless($actor instanceof User, 403);
        abort_unless(TenantAccess::allows($actor, 'shop.courier.workspace'), 403);
        $provider = ShippingProvider::query()->where('user_id', $actor->id)->whereIn('type', [2, 3])
            ->where('is_active', true)->whereNull('quota_disabled_at')->firstOrFail();
        $db = DB::connection('tenant');
        $record = $db->table('shipments as s')->join('orders as o', 'o.id', '=', 's.order_id')
            ->join('order_revisions as r', 'r.id', '=', 's.shipped_revision_id')
            ->where('s.uuid', $shipment)->where('s.provider_id', $provider->id)
            ->first(['s.*', 'o.number', 'r.uuid as revision_uuid', 'r.recipient_first_name', 'r.recipient_last_name',
                'r.phone', 'r.address', 'r.province_name', 'r.municipality_name', 'r.pickup_point_snapshot',
                'r.order_total', 'r.applied_subtotal', 'r.amount_to_collect', 'r.customer_shipping_fee', 'r.customer_note']);
        abort_if($record === null, 404);
        $items = $db->table('order_items')->where('revision_id', $record->shipped_revision_id)
            ->orderBy('id')->get(['product_name', 'variant_name', 'sku', 'quantity', 'applied_unit_price', 'line_total',
                'options_snapshot', 'customization_text']);
        $history = $db->table('shipment_events')->where('shipment_id', $record->id)->orderByDesc('id')
            ->paginate(30, ['event_type', 'logistics_status', 'reason', 'courier_label', 'observed_at'], 'history_page');
        $expectedState = $delivery->state($record);

        $courierName = trim(($provider->user?->first_name ?? '').' '.($provider->user?->last_name ?? '')) ?: $provider->name;

        return response()->view('tenant.pages.courier.show', compact('record', 'items', 'history', 'provider', 'courierName', 'expectedState'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function transition(CourierShipmentTransitionRequest $request, string $shipment,
        PrivateCourierDelivery $delivery): RedirectResponse
    {
        $delivery->courierTransition($request->user('tenant'), $shipment, $request->validated());

        return to_route('tenant.courier.shipments.show', $shipment)->with('status', 'État du colis enregistré.');
    }
}

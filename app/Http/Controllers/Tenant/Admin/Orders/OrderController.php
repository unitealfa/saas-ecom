<?php

namespace App\Http\Controllers\Tenant\Admin\Orders;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Orders\CancelOrderRequest;
use App\Http\Requests\Tenant\Orders\ConfirmOrderRequest;
use App\Models\Tenant\Orders\Order;
use App\Services\Tenant\Orders\OrderCancellation;
use App\Services\Tenant\Orders\OrderConfirmation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class OrderController extends Controller
{
    public function index(Request $request)
    {
        Gate::forUser($request->user('tenant'))->authorize('viewAny', Order::class);
        $orders = DB::connection('tenant')->table('orders as o')->join('order_revisions as r', function ($join): void {
            $join->on('r.id', '=', 'o.current_revision_id')->on('r.order_id', '=', 'o.id');
        })->orderByDesc('o.id')->paginate(20, ['o.uuid', 'o.number', 'o.commercial_status', 'o.cancelled_at',
            'o.created_at', 'r.recipient_first_name', 'r.recipient_last_name', 'r.order_total', 'r.currency']);
        return view('tenant.pages.admin.orders.index', compact('orders'));
    }

    public function show(Request $request, string $order)
    {
        Gate::forUser($request->user('tenant'))->authorize('viewAny', Order::class);
        $db = DB::connection('tenant');
        $order = $db->table('orders as o')->join('order_revisions as r', function ($join): void {
            $join->on('r.id', '=', 'o.current_revision_id')->on('r.order_id', '=', 'o.id');
        })->where('o.uuid', $order)->first(['o.id', 'o.uuid', 'o.number', 'o.commercial_status', 'o.lock_version',
            'o.cancelled_at', 'o.cancellation_reason', 'o.confirmed_revision_id', 'r.id as revision_id', 'r.uuid as revision_uuid',
            'r.recipient_first_name', 'r.recipient_last_name', 'r.phone', 'r.address', 'r.province_name',
            'r.municipality_name', 'r.order_total', 'r.customer_shipping_fee', 'r.currency']);
        abort_if($order === null, 404);
        $items = $db->table('order_items')->where('revision_id', $order->revision_id)->orderBy('id')
            ->get(['product_name', 'variant_name', 'sku', 'quantity', 'customization_text', 'line_total', 'reservation_status']);
        $canCancel = Gate::forUser($request->user('tenant'))->allows('cancel', Order::class);
        $canConfirm = Gate::forUser($request->user('tenant'))->allows('confirm', Order::class);
        return view('tenant.pages.admin.orders.show', compact('order', 'items', 'canCancel', 'canConfirm'));
    }

    public function cancel(CancelOrderRequest $request, string $order, OrderCancellation $cancellation)
    {
        $cancellation->cancel($request->user('tenant'), $order, (int) $request->validated('expected_version'), $request->validated('reason'));
        return to_route('tenant.admin.orders.show', $order)->with('status', 'Commande annulée et stock libéré.');
    }

    public function confirm(ConfirmOrderRequest $request, string $order, OrderConfirmation $confirmation)
    {
        $confirmation->confirm($request->user('tenant'), $order, (int) $request->validated('expected_version'), $request->validated('revision_uuid'));
        return to_route('tenant.admin.orders.show', $order)->with('status', 'Commande confirmée.');
    }
}

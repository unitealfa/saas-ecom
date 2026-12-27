<?php

namespace App\Http\Controllers\Tenant\Admin\Orders;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Shop\Shop;
use App\Services\Tenant\Orders\OrderLabels;
use App\Services\Tenant\Orders\OrderReadAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class OrderController extends Controller
{
    private function authorizeRead(Request $request): void
    {
        abort_unless(OrderReadAccess::allows($request->user('tenant')), 403);
    }

    private function orders(): Builder
    {
        return DB::connection('tenant')->table('orders as o')
            ->leftJoin('order_revisions as r', function ($join): void {
                $join->on('r.id', '=', 'o.current_revision_id')->on('r.order_id', '=', 'o.id');
            })
            ->select([
                'o.id', 'o.uuid', 'o.number', 'o.order_type', 'o.channel', 'o.commercial_status',
                'o.created_at', 'o.validated_at', 'o.data_policy_version', 'o.current_revision_id',
                'o.confirmed_revision_id', 'r.recipient_first_name', 'r.recipient_last_name',
                'r.phone', 'r.province_name', 'r.municipality_name', 'r.delivery_mode',
                'r.order_total', 'r.currency',
            ]);
    }

    public function index(Request $request): Response
    {
        $this->authorizeRead($request);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'integer', 'in:1,2,5'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = $this->orders();
        $search = trim($filters['q'] ?? '');
        if ($search !== '') {
            $pattern = '%'.$search.'%';
            $query->where(function (Builder $q) use ($pattern): void {
                $q->where('o.number', 'like', $pattern)->orWhere('r.recipient_first_name', 'like', $pattern)
                    ->orWhere('r.recipient_last_name', 'like', $pattern)->orWhere('r.phone', 'like', $pattern);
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

    public function show(Request $request, string $order): Response
    {
        $this->authorizeRead($request);
        $input = $request->validate(['revision' => ['nullable', 'uuid']]);
        $record = $this->orders()->where('o.uuid', $order)->first();
        abort_if($record === null, 404);
        $db = DB::connection('tenant');
        $revisions = $db->table('order_revisions')->where('order_id', $record->id)
            ->orderByDesc('revision_number')->get(['id', 'uuid', 'revision_number', 'created_at']);
        $revision = $revisions->first(fn ($r) => isset($input['revision'])
            ? $r->uuid === $input['revision'] : (int) $r->id === (int) $record->current_revision_id);
        abort_if(isset($input['revision']) && $revision === null, 404);
        $snapshot = $revision === null ? null : $db->table('order_revisions')
            ->where('order_id', $record->id)->where('id', $revision->id)->first();
        $items = $revision === null ? collect() : $db->table('order_items')
            ->where('revision_id', $revision->id)->orderBy('id')->get([
                'product_name', 'variant_name', 'sku', 'quantity', 'applied_unit_price',
                'line_total', 'customization_text', 'options_snapshot',
            ]);
        $history = $db->table('order_history')->where('order_id', $record->id)
            ->orderByDesc('id')->limit(50)->get(['action', 'note', 'new_status', 'created_at']);
        $shipment = $db->table('shipments')->where('order_id', $record->id)
            ->first(['status', 'tracking', 'merchant_reference', 'external_reference', 'shipped_at', 'delivered_at']);
        $shopName = Shop::sole()->shop_name;

        return response()->view('tenant.pages.admin.orders.show', compact(
            'record', 'revisions', 'revision', 'snapshot', 'items', 'history', 'shipment', 'shopName',
        ))->header('Cache-Control', 'private, no-store');
    }
}

<?php

namespace App\Http\Controllers\Tenant\Admin\Stock;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Stock\StoreStockMovementRequest;
use App\Http\Requests\Tenant\Stock\TransformStockRequest;
use App\Models\Tenant\Products\ProductVariant;
use App\Services\Tenant\Stock\StockManager;
use App\Services\Tenant\Stock\StockTransformation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final class StockController extends Controller
{
    public function index(Request $request): View
    {
        Gate::forUser($request->user('tenant'))->authorize('viewAny', ProductVariant::class);
        $search = $request->query('search', '');
        $search = is_string($search) ? mb_substr(trim($search), 0, 100) : '';
        $variants = ProductVariant::with('product')->whereHas('product')
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('sku', 'like', '%'.addcslashes($search, '\\%_').'%')
                ->orWhereHas('product', fn ($p) => $p->where('name', 'like', '%'.addcslashes($search, '\\%_').'%'))))
            ->orderBy('id')->paginate(20)->withQueryString();

        return view('tenant.pages.admin.stock.index', compact('variants', 'search'));
    }

    public function show(Request $request, string $variant, StockManager $stock): View
    {
        Gate::forUser($request->user('tenant'))->authorize('viewAny', ProductVariant::class);
        $variant = ProductVariant::with('product')->where('uuid', $variant)->firstOrFail();
        abort_if($variant->product === null, 404);
        $query = DB::connection('tenant')->table('stock_movements')->where('variant_id', $variant->id);
        $hasHistory = (clone $query)->exists();
        $movements = $query->orderByDesc('variant_sequence')->paginate(20);
        $totals = $stock->reconciliation($variant);
        $destinations = Gate::forUser($request->user('tenant'))->allows('transform', ProductVariant::class)
            ? ProductVariant::with('product')->whereHas('product')->where('id', '!=', $variant->id)->orderBy('label')->get()
            : collect();

        return view('tenant.pages.admin.stock.show', ['variant' => $variant, 'movements' => $movements,
            'consistent' => $stock->consistent($variant, $totals), 'totals' => $totals, 'expectedState' => $stock->state($variant),
            'hasHistory' => $hasHistory, 'operationUuid' => (string) Str::uuid(), 'adjustmentUuid' => (string) Str::uuid(),
            'transformationUuid' => (string) Str::uuid(), 'destinations' => $destinations, 'stock' => $stock]);
    }

    public function store(StoreStockMovementRequest $request, string $variant, StockManager $stock): RedirectResponse
    {
        $stock->record($request->user('tenant'), $variant, $request->validated());

        return to_route('tenant.admin.stock.show', $variant)->with('status', 'Mouvement de stock enregistré.');
    }

    public function transform(TransformStockRequest $request, string $variant, StockTransformation $transformation): RedirectResponse
    {
        $transformation->run($request->user('tenant'), $variant, $request->validated());

        return to_route('tenant.admin.stock.show', $variant)->with('status', 'Transformation de stock enregistrée.');
    }
}

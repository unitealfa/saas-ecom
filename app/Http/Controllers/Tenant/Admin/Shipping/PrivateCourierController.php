<?php

namespace App\Http\Controllers\Tenant\Admin\Shipping;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Shipping\AddPrivateCourierRequest;
use App\Http\Requests\Tenant\Shipping\UpdatePrivateCourierRequest;
use App\Models\Tenant\Shipping\ShippingProvider;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Shipping\PrivateCourierManagement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

final class PrivateCourierController extends Controller
{
    public function index(Request $request): View
    {
        Gate::forUser($request->user('tenant'))->authorize('manage', ShippingProvider::class);
        $providers = ShippingProvider::query()->with('user')->whereIn('type', [2, 3])->orderByDesc('is_active')->orderBy('name')->paginate(20);
        $linked = ShippingProvider::query()->whereIn('type', [2, 3])->pluck('user_id');
        $members = User::query()->where('status', 1)->where('membership_status', 1)->whereNotNull('joined_at')
            ->whereNotNull('email_verified_at')->whereNull('quota_disabled_at')->whereNotIn('id', $linked)
            ->orderBy('last_name')->orderBy('first_name')->get(['uuid', 'first_name', 'last_name', 'email', 'phone']);
        $shopName = DB::connection('tenant')->table('shop')->where('singleton', 1)->value('shop_name');

        return view('tenant.pages.admin.shipping.couriers', compact('providers', 'members', 'shopName'));
    }

    public function store(AddPrivateCourierRequest $request, PrivateCourierManagement $management): RedirectResponse
    {
        $management->add($request->user('tenant'), $request->validated('user_uuid'));

        return to_route('tenant.admin.shipping.couriers.index')->with('status', 'Livreur privé ajouté. Le livreur se connecte avec son compte employé de cette boutique.');
    }

    public function update(UpdatePrivateCourierRequest $request, string $courier, PrivateCourierManagement $management): RedirectResponse
    {
        $provider = ShippingProvider::query()->where('uuid', $courier)->whereIn('type', [2, 3])->firstOrFail();
        $management->update($request->user('tenant'), $provider, $request->validated());

        $status = $request->validated('action') === 'remove'
            ? 'Accès livreur supprimé.'
            : ($request->boolean('is_active') ? 'Accès livreur activé.' : 'Accès livreur désactivé.');

        return to_route('tenant.admin.shipping.couriers.index')->with('status', $status);
    }
}

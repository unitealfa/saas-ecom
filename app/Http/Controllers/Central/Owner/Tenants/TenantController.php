<?php

namespace App\Http\Controllers\Central\Owner\Tenants;

use App\DTOs\Tenant\Shop\ShopSettings;
use App\Enums\Central\Tenants\StatusEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Central\Tenants\StoreOwnedTenantRequest;
use App\Models\Central\Tenants\Tenant;
use App\Models\Central\Users\User;
use App\Services\Central\Tenants\TenantCreator;
use App\Services\Central\Tenants\TenantProvisioningRetry;
use App\Services\Central\Tenants\TenantStatusService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TenantController extends Controller
{
    public function archive(Request $request, Tenant $tenant, TenantStatusService $statuses): RedirectResponse
    {
        Gate::authorize('archiveOwn', $tenant);
        $data = $request->validate(['expected_status' => ['required', Rule::enum(StatusEnum::class)]]);
        $statuses->change($this->centralActor(), $tenant, 'archiveOwn', StatusEnum::from((int) $data['expected_status']), null);

        return redirect()->route('dashboard')->with('status', 'Boutique archivée. Ses données sont conservées.');
    }

    public function create(Request $request): View|RedirectResponse
    {
        $owner = $this->centralActor()->fresh();
        abort_unless($owner instanceof User, 403);
        Gate::forUser($owner)->authorize('createOwned', [Tenant::class, $owner]);

        if (! $owner->tenants()->exists()) {
            return redirect()->route('owner.first-shop');
        }

        if (! $request->session()->has('additional_shop_creation_key')) {
            $request->session()->put('additional_shop_creation_key', (string) Str::uuid());
        }

        return view('central.pages.owner.tenants.first-shop', [
            'settings' => ShopSettings::fromArray()->toArray(),
            'additional' => true,
        ]);
    }

    public function store(StoreOwnedTenantRequest $request, TenantCreator $creator): RedirectResponse
    {
        $creator->createOwned($this->centralActor(), $request->toDto());
        $request->session()->forget('additional_shop_creation_key');

        return redirect()->route('registration.status')
            ->with('status', 'Boutique enregistrée. Sa préparation est en cours.');
    }

    public function retry(Tenant $tenant, TenantProvisioningRetry $retry): RedirectResponse
    {
        Gate::authorize('retryProvisioning', $tenant);

        $retry->retry($this->centralActor(), $tenant);

        return redirect()->route('registration.status')
            ->with('status', 'La reprise a été demandée. Les informations de votre boutique sont conservées.');
    }
}

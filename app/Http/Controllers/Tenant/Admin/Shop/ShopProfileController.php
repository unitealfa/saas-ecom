<?php

namespace App\Http\Controllers\Tenant\Admin\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Shop\UpdateShopProfileRequest;
use App\Services\Tenant\Shop\ShopProfileService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ShopProfileController extends Controller
{
    public function __construct(private ShopProfileService $profiles) {}

    public function index(Request $request): View
    {
        $actor = $this->tenantActor();
        $shop = $this->profiles->shop();
        Gate::forUser($actor)->authorize('view', $shop);

        return view('tenant.pages.admin.shop.profile', [
            'shop' => $shop, 'expectedState' => $this->profiles->token($shop),
            'userName' => trim($actor->first_name.' '.$actor->last_name),
        ]);
    }

    public function identity(): View
    {
        $actor = $this->tenantActor();
        $shop = $this->profiles->shop();
        Gate::forUser($actor)->authorize('view', $shop);

        return view('tenant.pages.admin.shop.profile', [
            'shop' => $shop, 'expectedState' => $this->profiles->token($shop),
            'userName' => trim($actor->first_name.' '.$actor->last_name),
            'visualIdentity' => true,
        ]);
    }

    public function updateIdentity(UpdateShopProfileRequest $request): RedirectResponse
    {
        $actor = $this->tenantActor();
        $this->profiles->update($actor, $request->validated(), $request->file('logo'), $request->file('favicon'), brandingOnly: true);

        return redirect()->route('tenant.admin.storefront.identity')->with('status', 'Identité visuelle enregistrée.');
    }

    public function rename(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'shop_name' => ['required', 'string', 'max:255'],
            'expected_profile_version' => ['required', 'integer', 'min:1'],
        ]);
        $name = trim($data['shop_name']);
        if ($name === '') {
            throw ValidationException::withMessages(['shop_name' => 'Le nom est obligatoire.']);
        }
        $this->profiles->rename($this->tenantActor(), $name, (int) $data['expected_profile_version']);

        return redirect()->route('tenant.admin.shop.profile')->with('status', 'Nom de la boutique enregistré.');
    }

    public function update(UpdateShopProfileRequest $request): RedirectResponse
    {
        $actor = $this->tenantActor();
        $this->profiles->update($actor, $request->validated(), $request->file('logo'), $request->file('favicon'));

        return redirect()->route('tenant.admin.shop.profile')->with('status', 'Profil de la boutique enregistré.');
    }
}

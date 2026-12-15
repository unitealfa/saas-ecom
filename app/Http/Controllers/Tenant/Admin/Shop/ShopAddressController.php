<?php

namespace App\Http\Controllers\Tenant\Admin\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Shop\ShopProfileActionRequest;
use App\Http\Requests\Tenant\Shop\StoreShopAddressRequest;
use App\Models\Tenant\Shop\ShopAddress;
use App\Services\Central\Geography\GeographyCatalog;
use App\Services\Tenant\Shop\ShopAddressService;
use App\Services\Tenant\Shop\ShopProfileService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ShopAddressController extends Controller
{
    public function __construct(private ShopProfileService $profiles, private ShopAddressService $addresses, private GeographyCatalog $geography) {}

    public function index(Request $request): View
    {
        return $this->page($request);
    }

    public function edit(Request $request, string $address): View
    {
        return $this->page($request, $address);
    }

    private function page(Request $request, ?string $uuid = null): View
    {
        $actor = $this->tenantActor();
        $shop = $this->profiles->shop();
        Gate::forUser($actor)->authorize('viewAny', [ShopAddress::class, $shop]);
        $editing = $uuid === null ? null : ShopAddress::query()->where('shop_id', $shop->id)->where('uuid', $uuid)->firstOrFail();
        if ($editing !== null) {
            Gate::forUser($actor)->authorize('update', $editing);
        }
        $items = $shop->addresses()->orderBy('position')->orderBy('id')->get();

        $options = $this->geography->shopAddressOptions();

        return view('tenant.pages.admin.shop.addresses', [
            'shop' => $shop, 'items' => $items, 'editing' => $editing,
            'provinces' => $options['provinces'],
            'municipalitiesByProvince' => $options['municipalities'],
            'tokens' => $items->mapWithKeys(fn (ShopAddress $item): array => [$item->uuid => $this->addresses->token($item)]),
            'userName' => trim($actor->first_name.' '.$actor->last_name),
        ]);
    }

    public function store(StoreShopAddressRequest $request): RedirectResponse
    {
        $actor = $this->tenantActor();
        $this->addresses->save($actor, $request->validated());

        return redirect()->route('tenant.admin.shop.addresses.index')->with('status', 'Adresse enregistrée.');
    }

    public function reorder(Request $request): RedirectResponse
    {
        $data = $request->validate(['items' => ['required', 'array', 'min:1'], 'items.*' => ['required', 'string', 'size:64']]);
        $this->addresses->reorder($this->tenantActor(), $data['items']);

        return redirect()->route('tenant.admin.shop.addresses.index')->with('status', 'Ordre des adresses enregistré.');
    }

    public function update(StoreShopAddressRequest $request, string $address): RedirectResponse
    {
        $actor = $this->tenantActor();
        $this->addresses->save($actor, $request->validated(), $address);

        return redirect()->route('tenant.admin.shop.addresses.index')->with('status', 'Adresse modifiée.');
    }

    public function destroy(ShopProfileActionRequest $request, string $address): RedirectResponse
    {
        $actor = $this->tenantActor();
        $this->addresses->archive($actor, $address, $request->validated('expected_state'));

        return redirect()->route('tenant.admin.shop.addresses.index')->with('status', 'Adresse archivée.');
    }
}

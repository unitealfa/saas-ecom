<?php

namespace App\Http\Controllers\Central\Admin\Shipping;

use App\Http\Controllers\Controller;
use App\Http\Requests\Central\Shipping\ShippingCarrierActionRequest;
use App\Http\Requests\Central\Shipping\StoreShippingCarrierRequest;
use App\Models\Central\Shipping\ShippingCarrier;
use App\Services\Central\Geography\GeographyCatalog;
use App\Services\Central\Shipping\ShippingCarrierService;
use App\Services\Central\Shipping\ShippingRateCatalog;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ShippingCarrierController extends Controller
{
    public function __construct(private readonly ShippingCarrierService $carriers) {}

    public function index(Request $request): View
    {
        $actor = $this->centralActor();
        Gate::forUser($actor)->authorize('viewAny', ShippingCarrier::class);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'archived' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'in:name,code,is_active'],
            'direction' => ['nullable', 'in:asc,desc'],
        ]);

        return view('central.pages.admin.shipping.carriers.index', [
            'carriers' => $this->carriers->search($actor, $filters),
        ]);
    }

    public function create(): View
    {
        Gate::forUser($this->centralActor())->authorize('create', ShippingCarrier::class);

        return view('central.pages.admin.shipping.carriers.create', ['carrier' => null]);
    }

    public function store(StoreShippingCarrierRequest $request): RedirectResponse
    {
        $carrier = $this->carriers->create(
            $this->centralActor(),
            $request->validated('code'),
            $request->validated('name'),
        );

        return $this->redirectWithStatus($carrier, 'Transporteur ajouté inactif. Vous pouvez l’activer avec le droit dédié.');
    }

    public function show(Request $request, ShippingCarrier $carrier, GeographyCatalog $geography,
        ShippingRateCatalog $rates): View
    {
        Gate::forUser($this->centralActor())->authorize('view', $carrier);
        $filters = $request->validate(['province_uuid' => ['nullable', 'uuid']]);
        $options = $geography->shopAddressOptions();
        $provinceUuid = $filters['province_uuid'] ?? null;
        abort_unless($provinceUuid === null || collect($options['provinces'])->contains('uuid', $provinceUuid), 404);
        $allReferenceRates = $rates->forCarrier($carrier->uuid);
        $referenceRates = $provinceUuid === null ? $allReferenceRates : array_values(array_filter(
            $allReferenceRates,
            static fn (array $rate): bool => $rate['province_uuid'] === $provinceUuid,
        ));
        $coveredProvinces = array_unique(array_column($allReferenceRates, 'province_uuid'));
        $missingProvinces = array_values(array_filter(
            $options['provinces'],
            static fn (array $province): bool => ! in_array($province['uuid'], $coveredProvinces, true),
        ));
        $returnProvinces = array_unique(array_column(array_filter(
            $allReferenceRates,
            static fn (array $rate): bool => $rate['service'] === 'return',
        ), 'province_uuid'));
        $missingReturnProvinces = array_values(array_filter(
            $options['provinces'],
            static fn (array $province): bool => ! in_array($province['uuid'], $returnProvinces, true),
        ));

        return view('central.pages.admin.shipping.carriers.show', compact(
            'carrier', 'options', 'provinceUuid', 'referenceRates', 'missingProvinces', 'missingReturnProvinces',
        ));
    }

    public function edit(ShippingCarrier $carrier): View
    {
        Gate::forUser($this->centralActor())->authorize('update', $carrier);

        return view('central.pages.admin.shipping.carriers.edit', compact('carrier'));
    }

    public function update(StoreShippingCarrierRequest $request, ShippingCarrier $carrier): RedirectResponse
    {
        $this->carriers->update(
            $this->centralActor(),
            $carrier,
            $request->validated('name'),
            $request->validated('expected_state'),
        );

        return $this->redirectWithStatus($carrier, 'Transporteur enregistré.');
    }

    public function activate(ShippingCarrierActionRequest $request, ShippingCarrier $carrier): RedirectResponse
    {
        $this->carriers->setActive(
            $this->centralActor(),
            $carrier,
            $request->boolean('is_active'),
            $request->validated('expected_state'),
        );

        return $this->redirectWithStatus($carrier, 'Disponibilité du transporteur enregistrée.');
    }

    public function archive(ShippingCarrierActionRequest $request, ShippingCarrier $carrier): RedirectResponse
    {
        $this->carriers->archive($this->centralActor(), $carrier, $request->validated('expected_state'));

        return $this->redirectWithStatus($carrier, 'Transporteur archivé. Son code reste réservé.');
    }

    /** Redirige vers la fiche si l'acteur peut la voir, sinon vers le tableau de bord. */
    private function redirectWithStatus(ShippingCarrier $carrier, string $message): RedirectResponse
    {
        $redirect = Gate::forUser($this->centralActor())->allows('view', $carrier)
            ? to_route('central.carriers.show', $carrier)
            : to_route('dashboard');

        return $redirect->with('status', $message);
    }
}

@php
    use App\Services\Tenant\Orders\OrderLabels as Labels;
@endphp
<x-tenant::layouts.app title="Mes colis" :shop-name="$courierName">
    <main class="mx-auto max-w-4xl space-y-5 p-4 md:p-8">
        <header><flux:heading size="xl">Mes colis</flux:heading><flux:text>Les colis actifs affectés à votre compte dans cette boutique.</flux:text></header>
        @if (session('status'))<p role="status" class="rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-emerald-900">{{ session('status') }}</p>@endif
        @forelse ($shipments as $shipment)
            <a href="{{ route('tenant.courier.shipments.show', $shipment->uuid, false) }}" class="block rounded-xl border p-4 hover:bg-zinc-50 dark:hover:bg-zinc-800">
                <div class="flex flex-wrap justify-between gap-2"><strong>Commande {{ $shipment->number }}</strong><span>{{ Labels::label(Labels::SHIPMENTS, $shipment->status) }}</span></div>
                <p class="mt-2">{{ trim(($shipment->recipient_first_name ?? '').' '.$shipment->recipient_last_name) }} · {{ $shipment->municipality_name }}, {{ $shipment->province_name }}</p>
                <p class="mt-1 text-sm">À encaisser : {{ number_format((float) $shipment->amount_to_collect, 2, ',', ' ') }} DZD</p>
            </a>
        @empty
            <p class="rounded-xl border border-dashed p-5">Aucun colis ne vous est actuellement attribué.</p>
        @endforelse
        {{ $shipments->links() }}
    </main>
</x-tenant::layouts.app>

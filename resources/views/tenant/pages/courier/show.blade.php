@php
    use App\Services\Tenant\Orders\OrderLabels as Labels;
@endphp
<x-tenant::layouts.app :title="'Colis '.$record->number" :shop-name="$courierName">
    <main class="mx-auto max-w-4xl space-y-5 p-4 md:p-8">
        <a href="{{ route('tenant.courier.index', absolute: false) }}" class="text-sm text-blue-700 underline">Retour à mes colis</a>
        @if (session('status'))<p role="status" class="rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-emerald-900">{{ session('status') }}</p>@endif
        @if (isset($errors) && $errors->any())<p role="alert" class="rounded-xl border border-red-300 bg-red-50 p-4 text-red-900">{{ $errors->first() }}</p>@endif
        <header class="space-y-1">
            <flux:heading size="xl">Commande {{ $record->number }}</flux:heading>
            <flux:text>Référence colis : {{ $record->uuid }}</flux:text>
            @if (filled($record->tracking))<flux:text>Suivi transporteur : {{ $record->tracking }}</flux:text>@endif
            <flux:text>Colis {{ Labels::label(Labels::SHIPMENTS, $record->status) }}</flux:text>
        </header>

        <section class="space-y-2 rounded-xl border p-5">
            <h2 class="text-lg font-semibold">Client</h2>
            <p>{{ trim(($record->recipient_first_name ?? '').' '.$record->recipient_last_name) }}</p>
            <a class="text-blue-700 underline" href="tel:{{ $record->phone }}">{{ $record->phone }}</a>
            <p>{{ $record->municipality_name }}, {{ $record->province_name }}</p>
            @if ((int) $record->delivery_mode === 1)
                <p class="whitespace-pre-line">{{ $record->address }}</p>
            @else
                @php($pickup = is_string($record->pickup_point_snapshot) ? json_decode($record->pickup_point_snapshot, true) : null)
                <p>Bureau : {{ is_array($pickup) ? ($pickup['name'] ?? 'Bureau enregistré') : 'Bureau enregistré' }}</p>
                @if (is_array($pickup) && filled($pickup['address'] ?? null))<p>{{ $pickup['address'] }}</p>@endif
            @endif
        </section>

        <section class="space-y-3 rounded-xl border p-5">
            <h2 class="text-lg font-semibold">Articles</h2>
            @foreach ($items as $item)
                <article class="border-t pt-3">
                    <p class="font-medium">{{ $item->product_name }} · {{ $item->variant_name }}</p>
                    <p class="text-sm">SKU {{ $item->sku }} · Quantité {{ $item->quantity }}</p>
                    @php($options = is_string($item->options_snapshot) ? json_decode($item->options_snapshot, true) : null)
                    @if (is_array($options) && $options !== [])
                        <p class="text-sm">Options : {{ collect($options)->map(fn ($value, $key) => is_array($value) ? implode(', ', $value) : $key.': '.$value)->implode(' · ') }}</p>
                    @endif
                    @if (filled($item->customization_text))<p class="whitespace-pre-line text-sm">Personnalisation : {{ $item->customization_text }}</p>@endif
                    <p class="text-sm">{{ number_format((float) $item->line_total, 2, ',', ' ') }} DZD</p>
                </article>
            @endforeach
            <dl class="grid grid-cols-2 gap-2 border-t pt-3 text-sm">
                <dt>Prix des produits</dt><dd>{{ number_format((float) $record->applied_subtotal, 2, ',', ' ') }} DZD</dd>
                <dt>Livraison</dt><dd>{{ number_format((float) $record->customer_shipping_fee, 2, ',', ' ') }} DZD</dd>
                <dt class="font-semibold">Total à encaisser</dt><dd class="font-semibold">{{ number_format((float) $record->amount_to_collect, 2, ',', ' ') }} DZD</dd>
            </dl>
        </section>
        @if (filled($record->customer_note))
            <section class="rounded-xl border p-5"><h2 class="font-semibold">Instructions de la commande</h2><p class="mt-2 whitespace-pre-line">{{ $record->customer_note }}</p></section>
        @endif

        @if ((int) $record->status === 1 || (int) $record->status === 2 || (int) $record->status === 5)
            <form method="POST" action="{{ route('tenant.courier.shipments.transition', $record->uuid, false) }}" class="space-y-3 rounded-xl border p-5">
                @csrf
                <input type="hidden" name="expected_state" value="{{ $expectedState }}">
                @if ((int) $record->status === 1)
                    <button name="action" value="accept" class="w-full rounded-lg bg-indigo-700 px-4 py-3 font-semibold text-white">Accepter le colis</button>
                    <label class="block text-sm">Motif si vous refusez cette attribution
                        <select name="reason" class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                            <option value="">Choisir un motif</option><option>Client absent</option><option>Client injoignable</option>
                            <option>Adresse incorrecte</option><option>Client refuse le colis</option>
                            <option>Client demande un autre jour</option><option>Autre</option>
                        </select>
                    </label>
                    <label class="block text-sm">Précision si « Autre »
                        <textarea name="reason_details" maxlength="1900" rows="2" class="mt-1 block w-full rounded-lg border bg-transparent p-2"></textarea>
                    </label>
                    <button name="action" value="decline" class="w-full rounded-lg border border-red-600 px-4 py-3 font-semibold text-red-700">Refuser l’attribution</button>
                @elseif ((int) $record->status === 2)
                    <button name="action" value="start" class="w-full rounded-lg bg-indigo-700 px-4 py-3 font-semibold text-white">Démarrer la livraison</button>
                    <label class="block text-sm">Cause si le colis ne peut pas être livré
                        <select name="reason" class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                            <option value="">Choisir une cause</option><option>Client absent</option><option>Client injoignable</option>
                            <option>Adresse incorrecte</option><option>Client refuse le colis</option>
                            <option>Client demande un autre jour</option><option>Autre</option>
                        </select>
                    </label>
                    <label class="block text-sm">Précision si « Autre »
                        <textarea name="reason_details" maxlength="1900" rows="2" class="mt-1 block w-full rounded-lg border bg-transparent p-2"></textarea>
                    </label>
                    <button name="action" value="failed" class="w-full rounded-lg border border-red-600 px-4 py-3 font-semibold text-red-700">Non livrée</button>
                @else
                    <button name="action" value="delivered" class="w-full rounded-lg bg-emerald-700 px-4 py-3 font-semibold text-white">Livrée</button>
                    <label class="block text-sm">Cause si le colis ne peut pas être livré
                        <select name="reason" class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                            <option value="">Choisir une cause</option><option>Client absent</option><option>Client injoignable</option>
                            <option>Adresse incorrecte</option><option>Client refuse le colis</option>
                            <option>Client demande un autre jour</option><option>Autre</option>
                        </select>
                    </label>
                    <label class="block text-sm">Précision si « Autre »
                        <textarea name="reason_details" maxlength="1900" rows="2" class="mt-1 block w-full rounded-lg border bg-transparent p-2"></textarea>
                    </label>
                    <button name="action" value="failed" class="w-full rounded-lg border border-red-600 px-4 py-3 font-semibold text-red-700">Non livrée</button>
                @endif
            </form>
        @endif

        <section class="rounded-xl border p-5"><h2 class="mb-3 text-lg font-semibold">Historique du colis</h2>
            <ul class="space-y-2 text-sm">
                @forelse ($history as $event)<li class="border-t pt-2">{{ $event->observed_at }} · {{ $event->courier_label }} · {{ Labels::label(Labels::SHIPMENTS, $event->logistics_status) }} · {{ $event->event_type }} @if ($event->reason) · {{ $event->reason }} @endif</li>
                @empty<li>Aucun événement.</li>@endforelse
            </ul>
            {{ $history->links() }}
        </section>
    </main>
</x-tenant::layouts.app>

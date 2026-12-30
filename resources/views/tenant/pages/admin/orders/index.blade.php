@php
    use App\Services\Tenant\Orders\OrderLabels as Labels;
@endphp
<x-tenant::layouts.app title="Commandes" :shop-name="$shopName">
    <div class="mx-auto max-w-7xl space-y-6 p-4 md:p-8">
        <header>
            <h1 class="text-2xl font-semibold">Commandes</h1>
            <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">Consultez les commandes, leur confirmation et leur suivi.</p>
        </header>
        <form method="GET" action="{{ route('tenant.admin.orders.index', absolute: false) }}"
            class="flex flex-wrap items-end gap-3 rounded-xl border border-slate-300 p-4 dark:border-slate-700">
            <label class="min-w-48 flex-1 text-sm font-medium">
                Rechercher
                <input name="q" value="{{ $search }}" maxlength="100" placeholder="Référence, client ou téléphone"
                    class="mt-1 block w-full rounded-lg border border-slate-300 bg-transparent px-3 py-2 dark:border-slate-600">
            </label>
            <label class="text-sm font-medium">
                Statut commande
                <select name="status" class="mt-1 block rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-600 dark:bg-slate-900">
                    <option value="">Tous les statuts</option>
                    @foreach (Labels::STATUSES as $code => $label)
                        <option value="{{ $code }}" @selected((string) ($filters['status'] ?? '') === (string) $code)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm font-medium">
                Colis
                <select name="shipment_status" class="mt-1 block rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-600 dark:bg-slate-900">
                    <option value="">Tous les états</option>
                    @foreach (Labels::SHIPMENTS as $code => $label)
                        <option value="{{ $code }}" @selected((string) ($filters['shipment_status'] ?? '') === (string) $code)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-sm font-medium">
                Livraison
                <select name="delivery_mode" class="mt-1 block rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-600 dark:bg-slate-900">
                    <option value="">Tous les modes</option>
                    @foreach (Labels::DELIVERY as $code => $label)
                        <option value="{{ $code }}" @selected((string) ($filters['delivery_mode'] ?? '') === (string) $code)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="min-w-52 text-sm font-medium">
                Entreprise ou livreur
                <select name="provider_uuid" class="mt-1 block max-w-xs rounded-lg border border-slate-300 bg-white px-3 py-2 dark:border-slate-600 dark:bg-slate-900">
                    <option value="">Toutes les solutions</option>
                    @foreach ($providerOptions as $provider)
                        <option value="{{ $provider->uuid }}" @selected(($filters['provider_uuid'] ?? '') === $provider->uuid)>{{ $provider->provider_name }}</option>
                    @endforeach
                </select>
            </label>
            <button class="rounded-lg bg-blue-700 px-4 py-2 font-medium text-white" type="submit">Filtrer</button>
            <a class="rounded-lg border px-4 py-2" href="{{ route('tenant.admin.orders.index', absolute: false) }}">Effacer</a>
        </form>
        <section aria-label="Liste des commandes" class="overflow-x-auto rounded-xl border border-slate-300 dark:border-slate-700">
            <table class="w-full text-left text-sm">
                <thead class="bg-slate-100 dark:bg-slate-800">
                    <tr>
                        @foreach (['Référence', 'Client', 'Téléphone', 'Date', 'Produits', 'Livraison', 'Total', 'État', 'Actions'] as $heading)
                            <th scope="col" class="whitespace-nowrap px-4 py-3 font-semibold">{{ $heading }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $order)
                        <tr class="border-t border-slate-200 dark:border-slate-700">
                            <th scope="row" class="px-4 py-3">
                                <a class="font-semibold text-blue-700 hover:underline dark:text-blue-300"
                                    href="{{ route('tenant.admin.orders.show', $order->uuid, false) }}">{{ $order->number }}</a>
                                @if ($order->has_possible_duplicate)
                                    <span class="ml-1 rounded bg-amber-100 px-2 py-1 text-xs text-amber-900">À vérifier : commande similaire</span>
                                @endif
                                @if ($order->data_policy_version === 'TEST-ONLY')
                                    <span class="ml-1 rounded bg-amber-100 px-2 py-1 text-xs text-amber-900">Test fictif</span>
                                @endif
                            </th>
                            <td class="px-4 py-3">{{ trim(($order->recipient_first_name ?? '').' '.($order->recipient_last_name ?? '')) ?: 'Non renseigné' }}</td>
                            <td class="whitespace-nowrap px-4 py-3">{{ $order->phone ?: '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-3">{{ $order->created_at ? \Illuminate\Support\Carbon::parse($order->created_at)->format('d/m/Y H:i') : '—' }}</td>
                            <td class="whitespace-nowrap px-4 py-3">{{ $order->applied_subtotal === null ? '—' : number_format((float) $order->applied_subtotal, 2, ',', ' ').' '.$order->currency }}</td>
                            <td class="px-4 py-3">
                                @php($carrierSnapshot = is_string($order->carrier_snapshot) ? json_decode($order->carrier_snapshot, true) : null)
                                @php($deliverySolution = ! is_array($carrierSnapshot) ? 'Solution à confirmer' : (($carrierSnapshot['type'] ?? null) === 'shop_delivery' ? 'Livraison par la boutique' : ($carrierSnapshot['name'] ?? 'Transporteur renseigné')))
                                <span>{{ $order->delivery_mode === null ? 'À définir' : Labels::label(Labels::DELIVERY, $order->delivery_mode) }}</span>
                                <span class="block text-xs text-slate-600 dark:text-slate-300">{{ $order->municipality_name ?? '—' }}, {{ $order->province_name ?? '—' }}</span>
                                <span class="block text-xs text-slate-600 dark:text-slate-300">{{ $deliverySolution }}</span>
                                <span class="block text-xs text-slate-600 dark:text-slate-300">Frais : {{ $order->customer_shipping_fee === null ? 'à confirmer' : number_format((float) $order->customer_shipping_fee, 2, ',', ' ').' '.$order->currency }}</span>
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                @if ($order->order_total === null)
                                    <span class="font-medium">À confirmer</span>
                                @else
                                    {{ number_format((float) $order->order_total, 2, ',', ' ') }} {{ $order->currency }}
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-4 py-3">
                                {{ Labels::orderStatus($order->commercial_status, $order->shipment_status, (bool) $order->cancelled_at) }}
                                @if ($order->shipment_status !== null)
                                    <span class="block text-xs text-slate-600 dark:text-slate-300">Colis : {{ Labels::label(Labels::SHIPMENTS, $order->shipment_status) }}</span>
                                    @if ($order->shipment_provider_name)<span class="block text-xs text-slate-600 dark:text-slate-300">{{ $order->shipment_provider_name }}</span>@endif
                                @endif
                            </td>
                            <td class="min-w-36 space-y-1 px-4 py-3">
                                <a class="block text-blue-700 underline dark:text-blue-300" href="{{ route('tenant.admin.orders.show', $order->uuid, false) }}">Consulter</a>
                                @if (! $order->cancelled_at && (int) $order->commercial_status === 1 && $order->confirmed_revision_id === null && $order->current_revision_id !== null)
                                    @if ($canConfirm)
                                        <a class="block text-blue-700 underline dark:text-blue-300" href="{{ route('tenant.admin.orders.show', $order->uuid, false) }}#order-actions">{{ $order->order_total === null ? 'Valider la livraison' : 'Valider' }}</a>
                                        @if ($order->order_total === null)
                                            <a class="block text-blue-700 underline dark:text-blue-300" href="{{ route('tenant.admin.orders.show', $order->uuid, false) }}#order-delivery">Modifier la livraison</a>
                                        @endif
                                    @endif
                                    @if ($canCancel)
                                        <a class="block text-red-700 underline dark:text-red-300" href="{{ route('tenant.admin.orders.show', $order->uuid, false) }}#order-actions">Annuler</a>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="p-8 text-center">Aucune commande trouvée.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
        {{ $orders->links() }}
    </div>
</x-tenant::layouts.app>

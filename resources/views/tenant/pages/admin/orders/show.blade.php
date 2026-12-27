@php
    use App\Services\Tenant\Orders\OrderLabels as Labels;
@endphp
<x-tenant::layouts.app :title="'Commande '.$record->number" :shop-name="$shopName">
    <div class="mx-auto max-w-6xl space-y-6 p-4 md:p-8">
        <a class="text-sm text-blue-700 underline dark:text-blue-300" href="{{ route('tenant.admin.orders.index', absolute: false) }}">Retour aux commandes</a>
        @if (session('status'))
            <p role="status" class="rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-emerald-900">{{ session('status') }}</p>
        @endif
        <header>
            <h1 class="text-2xl font-semibold">Commande {{ $record->number }}</h1>
            <p class="mt-1">{{ $record->cancelled_at ? 'Annulée' : Labels::label(Labels::STATUSES, $record->commercial_status) }} · {{ Labels::label(Labels::TYPES, $record->order_type) }} · {{ Labels::label(Labels::CHANNELS, $record->channel) }}</p>
            @if ($record->data_policy_version === 'TEST-ONLY')
                <p class="mt-2 inline-block rounded bg-amber-100 px-3 py-1 text-sm text-amber-900">Commande fictive de test</p>
            @endif
            @if ($record->cancelled_at && $record->cancellation_reason)
                <p class="mt-2 text-sm">Motif d’annulation : {{ $record->cancellation_reason }}</p>
            @endif
        </header>

        @if ($revisions->isNotEmpty())
            <nav aria-label="Versions de la commande" class="flex flex-wrap items-center gap-2 text-sm">
                <span>Version consultée</span>
                @foreach ($revisions as $version)
                    <a class="rounded-lg border px-3 py-2 {{ $revision?->id === $version->id ? 'font-bold' : '' }}"
                        @if ($revision?->id === $version->id) aria-current="true" @endif
                        href="{{ route('tenant.admin.orders.show', ['order' => $record->uuid, 'revision' => $version->uuid], false) }}">
                        Version {{ $version->revision_number }}
                        @if ((int) $version->id === (int) $record->confirmed_revision_id) · Confirmée @endif
                        @if ((int) $version->id === (int) $record->current_revision_id) · Courante @endif
                    </a>
                @endforeach
            </nav>
        @endif

        @if ($snapshot === null)
            <p role="alert" class="rounded-xl border p-4">Aucune version courante disponible pour cette commande.</p>
        @else
            <div class="grid gap-4 md:grid-cols-2">
                <section class="rounded-xl border border-slate-300 p-5 dark:border-slate-700">
                    <h2 class="mb-3 text-lg font-semibold">Client</h2>
                    <dl class="space-y-2 text-sm">
                        <div><dt class="font-medium">Nom</dt><dd>{{ trim(($snapshot->recipient_first_name ?? '').' '.($snapshot->recipient_last_name ?? '')) }}</dd></div>
                        <div><dt class="font-medium">Téléphone</dt><dd>{{ $snapshot->phone }}</dd></div>
                        @if ($snapshot->secondary_phone)<div><dt class="font-medium">Téléphone 2</dt><dd>{{ $snapshot->secondary_phone }}</dd></div>@endif
                        @if ($snapshot->email)<div><dt class="font-medium">E-mail</dt><dd>{{ $snapshot->email }}</dd></div>@endif
                    </dl>
                </section>
                <section class="rounded-xl border border-slate-300 p-5 dark:border-slate-700">
                    <h2 class="mb-3 text-lg font-semibold">Livraison</h2>
                    <dl class="space-y-2 text-sm">
                        <div><dt class="font-medium">Mode</dt><dd>{{ Labels::label(Labels::DELIVERY, $snapshot->delivery_mode) }}</dd></div>
                        <div><dt class="font-medium">Wilaya / commune</dt><dd>{{ $snapshot->province_name }} / {{ $snapshot->municipality_name }}</dd></div>
                        <div><dt class="font-medium">Adresse</dt><dd class="whitespace-pre-line">{{ $snapshot->address }}</dd></div>
                        @if ($snapshot->postal_code)<div><dt class="font-medium">Code postal</dt><dd>{{ $snapshot->postal_code }}</dd></div>@endif
                        @if ($snapshot->customer_note)<div><dt class="font-medium">Note client</dt><dd class="whitespace-pre-line">{{ $snapshot->customer_note }}</dd></div>@endif
                    </dl>
                </section>
            </div>

            <section class="space-y-3 rounded-xl border border-slate-300 p-5 dark:border-slate-700">
                <h2 class="text-lg font-semibold">Articles</h2>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead><tr><th class="py-2">Produit</th><th>Quantité</th><th>Prix unitaire</th><th>Total</th></tr></thead>
                        <tbody>
                            @forelse ($items as $item)
                                <tr class="border-t border-slate-200 dark:border-slate-700">
                                    <td class="py-3">{{ $item->product_name }} · {{ $item->variant_name }}<div class="text-xs">SKU {{ $item->sku }}</div>
                                        @if ($item->options_snapshot)
                                            @foreach (\Illuminate\Support\Arr::dot((array) json_decode($item->options_snapshot, true)) as $option => $value)
                                                @if (is_scalar($value))<div class="text-xs">{{ $option }} · {{ $value }}</div>@endif
                                            @endforeach
                                        @endif
                                        @if ($item->customization_text)<div class="whitespace-pre-line text-xs">{{ $item->customization_text }}</div>@endif
                                    </td>
                                    <td>{{ $item->quantity }}</td>
                                    <td>{{ number_format((float) $item->applied_unit_price, 2, ',', ' ') }} {{ $snapshot->currency }}</td>
                                    <td>{{ number_format((float) $item->line_total, 2, ',', ' ') }} {{ $snapshot->currency }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="py-3">Aucun article dans cette version.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <dl class="space-y-1 border-t pt-3 text-sm">
                    @foreach (['applied_subtotal' => 'Sous-total', 'customer_shipping_fee' => 'Livraison facturée', 'shipping_discount' => 'Remise livraison', 'order_total' => 'Total commande', 'amount_to_collect' => 'Montant à encaisser'] as $field => $label)
                        <div class="flex justify-between gap-3"><dt>{{ $label }}</dt><dd class="font-medium">{{ number_format((float) $snapshot->{$field}, 2, ',', ' ') }} {{ $snapshot->currency }}</dd></div>
                    @endforeach
                </dl>
            </section>

            @if ($isCurrentRevision && $record->cancelled_at === null && (int) $record->commercial_status === 1 && $record->confirmed_revision_id === null)
                @if ($canConfirm)
                    <form method="POST" action="{{ route('tenant.admin.orders.confirm', $record->uuid, false) }}" class="space-y-3 rounded-xl border border-indigo-100 p-5 dark:border-indigo-900">
                        @csrf
                        <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                        <input type="hidden" name="revision_uuid" value="{{ $revision->uuid }}">
                        <h2 class="text-lg font-semibold">Confirmer la commande</h2>
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="customer_agreed" value="1" required> Le client a confirmé les articles et le total après échange.</label>
                        <button type="submit" class="rounded-lg bg-blue-700 px-4 py-2 font-medium text-white">Confirmer</button>
                    </form>
                @endif
                @if ($canCancel)
                    <form method="POST" action="{{ route('tenant.admin.orders.cancel', $record->uuid, false) }}" class="space-y-3 rounded-xl border border-red-200 p-5 dark:border-red-900">
                        @csrf
                        <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                        <h2 class="text-lg font-semibold">Annuler la commande</h2>
                        <p class="text-sm">La réservation de stock éventuelle sera libérée.</p>
                        <label class="block text-sm">Motif (facultatif)<textarea name="reason" maxlength="4000" rows="3" class="mt-1 block w-full rounded-lg border bg-transparent p-2"></textarea></label>
                        <button type="submit" class="rounded-lg bg-red-700 px-4 py-2 font-medium text-white">Annuler la commande</button>
                    </form>
                @endif
            @endif
        @endif

        <section class="rounded-xl border border-slate-300 p-5 dark:border-slate-700">
            <h2 class="mb-3 text-lg font-semibold">Expédition</h2>
            @if ($shipment)
                <p>Transporteur : {{ $shipment->provider_name ?? 'Non renseigné' }}</p>
                <p>Statut : {{ Labels::label(Labels::SHIPMENTS, $shipment->status) }}</p>
                <p>Suivi : {{ $shipment->tracking ?? 'Non renseigné' }}</p>
                <p>Référence marchand : {{ $shipment->merchant_reference ?? 'Non renseignée' }}</p>
                <p>Référence externe : {{ $shipment->external_reference ?? 'Non renseignée' }}</p>
                @if ($shipment->weight_kg !== null)<p>Poids : {{ $shipment->weight_kg }} kg</p>@endif
                <p>Fragile : {{ $shipment->is_fragile ? 'Oui' : 'Non' }}</p>
                @if ($shipment->shipped_at)<p>Expédiée le : {{ $shipment->shipped_at }}</p>@endif
                @if ($shipment->delivered_at)<p>Livrée le : {{ $shipment->delivered_at }}</p>@endif
            @else
                <p class="text-sm">Aucune expédition enregistrée.</p>
            @endif
        </section>

        <section class="rounded-xl border border-slate-300 p-5 dark:border-slate-700">
            <h2 class="mb-3 text-lg font-semibold">Historique</h2>
            <p class="mb-2 text-xs">Les 50 dernières entrées.</p>
            <ul class="space-y-2 text-sm">
                @forelse ($history as $entry)
                    <li class="border-t py-2">{{ $entry->created_at }} · {{ $entry->action }}
                        @if ($entry->new_status !== null) · {{ Labels::label(Labels::STATUSES, $entry->new_status) }} @endif
                        @if ($entry->note)<p class="whitespace-pre-line">{{ $entry->note }}</p>@endif
                    </li>
                @empty
                    <li>Aucun événement enregistré.</li>
                @endforelse
            </ul>
        </section>
    </div>
</x-tenant::layouts.app>

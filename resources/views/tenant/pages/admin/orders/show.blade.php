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
            @if ($snapshot !== null && $isCurrentRevision && $record->cancelled_at === null && (int) $record->commercial_status === 1 && $record->confirmed_revision_id === null && $canConfirm && $snapshot->order_total === null)
                <a class="mt-3 inline-flex rounded-lg border border-amber-500 px-4 py-2 text-sm font-medium text-amber-900 dark:text-amber-200" href="#order-delivery">Modifier la livraison</a>
            @endif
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
                        <div><dt class="font-medium">Mode</dt><dd>{{ $snapshot->delivery_mode === null ? 'À définir' : Labels::label(Labels::DELIVERY, $snapshot->delivery_mode) }}</dd></div>
                        <div><dt class="font-medium">Wilaya / commune</dt><dd>{{ $snapshot->province_name }} / {{ $snapshot->municipality_name }}</dd></div>
                        @if ($snapshot->address)<div><dt class="font-medium">Adresse</dt><dd class="whitespace-pre-line">{{ $snapshot->address }}</dd></div>@endif
                        @if ($snapshot->pickup_point_snapshot)
                            @php($pickup = json_decode($snapshot->pickup_point_snapshot, true))
                            <div><dt class="font-medium">Bureau de livraison</dt><dd>{{ $pickup['carrier_name'] ?? '' }} · {{ $pickup['name'] ?? '' }}<br>{{ $pickup['address'] ?? '' }}</dd></div>
                        @endif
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
                                        @if ($canChangeVariant && (int) $item->reservation_status === 1)
                                            <form method="POST" action="{{ route('tenant.admin.orders.items.variant', ['order' => $record->uuid, 'item' => $item->uuid], false) }}" class="mt-3 space-y-2 rounded-lg border border-slate-200 p-3 dark:border-slate-700">
                                                @csrf
                                                <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                                                <input type="hidden" name="revision_uuid" value="{{ $revision->uuid }}">
                                                <label class="block text-xs font-medium">Changer la variante
                                                    <select name="variant_uuid" required class="mt-1 block w-full rounded-lg border bg-transparent p-2 text-sm">
                                                        @php($availableVariants = $variantOptionsByProduct->get($item->product_id, collect()))
                                                        @if (! $availableVariants->contains('uuid', $item->variant_uuid))
                                                            <option value="" selected disabled>Choisir une variante disponible</option>
                                                        @endif
                                                        @foreach ($availableVariants as $variantOption)
                                                            @php($available = (int) $variantOption->physical_stock - (int) $variantOption->reserved_stock + ((int) $variantOption->id === (int) $item->variant_id ? (int) $item->quantity : 0))
                                                            <option value="{{ $variantOption->uuid }}" @selected($variantOption->uuid === $item->variant_uuid) @disabled($variantOption->uuid !== $item->variant_uuid && $available < (int) $item->quantity)>
                                                                {{ $variantOption->label }} · SKU {{ $variantOption->sku }} · {{ max(0, $available) }} disponible(s)
                                                            </option>
                                                        @endforeach
                                                    </select>
                                                </label>
                                                <button type="submit" class="rounded-lg border border-blue-600 px-3 py-2 text-sm font-medium text-blue-700 dark:text-blue-300">Enregistrer la variante</button>
                                            </form>
                                        @endif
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
                    @php($carrierSnapshot = is_string($snapshot->carrier_snapshot ?? null) ? json_decode($snapshot->carrier_snapshot, true) : null)
                    <div class="flex justify-between gap-3"><dt>Transporteur choisi</dt><dd class="font-medium">{{ is_array($carrierSnapshot) ? ($carrierSnapshot['name'] ?? 'Non renseigné') : 'Non renseigné' }}</dd></div>
                    @if (is_array($carrierSnapshot['rate'] ?? null))<div class="flex justify-between gap-3"><dt>Tarif transporteur de référence</dt><dd class="font-medium">{{ $carrierSnapshot['rate']['amount'] }} {{ $carrierSnapshot['rate']['currency'] }} · indicatif</dd></div>@endif
                    @foreach (['applied_subtotal' => 'Sous-total produits', 'customer_shipping_fee' => 'Frais de livraison', 'shipping_discount' => 'Remise livraison', 'order_total' => 'Total commande', 'amount_to_collect' => 'Montant à encaisser'] as $field => $label)
                        <div class="flex justify-between gap-3"><dt>{{ $label }}</dt><dd class="font-medium">{{ $snapshot->{$field} === null ? 'À confirmer' : number_format((float) $snapshot->{$field}, 2, ',', ' ').' '.$snapshot->currency }}</dd></div>
                    @endforeach
                </dl>
            </section>

            @if ($isCurrentRevision && $record->cancelled_at === null && (int) $record->commercial_status === 1 && $record->confirmed_revision_id === null)
                <section id="order-actions" class="space-y-4 rounded-xl border border-slate-300 p-5 dark:border-slate-700">
                    <h2 class="text-lg font-semibold">Actions disponibles</h2>
                @if ($canConfirm)
                    @if ($snapshot->order_total === null)
                        <form id="order-delivery" method="POST" action="{{ route('tenant.admin.orders.delivery', $record->uuid, false) }}" class="space-y-4 rounded-xl border border-amber-200 p-5 dark:border-amber-900">
                            @csrf
                            <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                            <input type="hidden" name="revision_uuid" value="{{ $revision->uuid }}">
                            <h2 class="text-lg font-semibold">Confirmer les informations de livraison</h2>
                            <p class="text-sm">Après avoir contacté le client, choisissez le mode et saisissez le tarif réellement convenu. Cette étape crée une nouvelle version de la commande.</p>
                            <label class="block text-sm">Organisation de la livraison
                                <select name="delivery_source" required class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                                    <option value="carrier" @selected($deliverySource === 'carrier')>Transporteur sélectionné</option>
                                    @if ($shopDeliveryRate !== null)
                                        <option value="shop" @selected($deliverySource === 'shop')>Livraison assurée par la boutique</option>
                                    @endif
                                </select>
                            </label>
                            <label class="block text-sm">Mode de livraison
                                <select name="delivery_mode" required class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                                    <option value="1" @selected((int) $snapshot->delivery_mode === 1)>À domicile</option>
                                    <option value="2" @selected((int) $snapshot->delivery_mode === 2) @disabled($deliverySource === 'shop')>Bureau de livraison</option>
                                </select>
                            </label>
                            <label class="block text-sm">Transporteur (si transporteur sélectionné)
                                <select name="carrier_uuid" class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                                    <option value="">Choisir un transporteur actif</option>
                                    @foreach ($carrierOptions as $carrier)
                                        <option value="{{ $carrier['uuid'] }}" @selected(($snapshot->carrier_uuid ?? null) === $carrier['uuid'])>{{ $carrier['name'] }}</option>
                                    @endforeach
                                </select>
                            </label>
                            @if ($shopDeliveryRate !== null)
                                <p class="rounded-lg bg-zinc-50 p-3 text-sm dark:bg-zinc-800">Tarif manuel de la boutique pour cette zone : {{ $shopDeliveryRate['amount'] }} {{ $shopDeliveryRate['currency'] }} à domicile. Vous pouvez convenir d’un autre montant avec le client avant confirmation.</p>
                            @endif
                            <label class="block text-sm">Adresse communiquée par le client (domicile)
                                <textarea name="address" maxlength="1000" rows="3" class="mt-1 block w-full rounded-lg border bg-transparent p-2">{{ $snapshot->address }}</textarea>
                            </label>
                            <label class="block text-sm">Bureau (si livraison en bureau)
                                <select name="pickup_point_uuid" class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                                    <option value="">Choisir un bureau actif</option>
                                    @foreach ($activePickupPoints as $point)
                                        @if ($point['province_uuid'] ?? false)
                                            <option value="{{ $point['uuid'] }}" data-carrier="{{ $point['carrier_uuid'] }}" @selected($snapshot->pickup_point_uuid === $point['uuid'])>{{ $point['carrier'] }} · {{ $point['name'] }} — {{ $point['province'] }}{{ $point['municipality'] ? ' / '.$point['municipality'] : '' }}</option>
                                        @endif
                                    @endforeach
                                </select>
                            </label>
                            <label class="block text-sm">Frais convenus avec le client ({{ $snapshot->currency }})
                                <input name="customer_shipping_fee" type="number" min="0" max="999999.99" step="0.01" required class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                            </label>
                            <button type="submit" class="rounded-lg bg-amber-700 px-4 py-2 font-medium text-white">Enregistrer la livraison</button>
                        </form>
                    @else
                    <form method="POST" action="{{ route('tenant.admin.orders.confirm', $record->uuid, false) }}" class="space-y-3 rounded-xl border border-indigo-100 p-5 dark:border-indigo-900">
                        @csrf
                        <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                        <input type="hidden" name="revision_uuid" value="{{ $revision->uuid }}">
                        <h3 class="text-base font-semibold">Valider la commande</h3>
                        <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="customer_agreed" value="1" required> Le client a confirmé les articles et le total après échange.</label>
                        <button type="submit" class="rounded-lg bg-blue-700 px-4 py-2 font-medium text-white">Valider</button>
                    </form>
                    @endif
                @endif
                @if ($canCancel)
                    <form method="POST" action="{{ route('tenant.admin.orders.cancel', $record->uuid, false) }}" class="space-y-3 rounded-xl border border-red-200 p-5 dark:border-red-900">
                        @csrf
                        <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                        <h3 class="text-base font-semibold">Annuler la commande</h3>
                        <p class="text-sm">La réservation de stock éventuelle sera libérée.</p>
                        <label class="block text-sm">Motif obligatoire<textarea name="reason" required maxlength="4000" rows="3" class="mt-1 block w-full rounded-lg border bg-transparent p-2"></textarea></label>
                        <button type="submit" class="rounded-lg bg-red-700 px-4 py-2 font-medium text-white">Annuler la commande</button>
                    </form>
                @endif
                </section>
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
                    <li class="border-t py-2">{{ $entry->created_at }} · {{ trim(($entry->first_name ?? '').' '.($entry->last_name ?? '')) ?: 'Système' }} · {{ $entry->action }}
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

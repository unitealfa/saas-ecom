@php
    use App\Services\Tenant\Orders\OrderLabels as Labels;
@endphp
<x-tenant::layouts.app :title="'Commande '.$record->number" :shop-name="$shopName">
    <div class="aydra-order-page mx-auto max-w-7xl space-y-6 p-4 md:p-8">
        <a class="text-sm text-blue-700 underline dark:text-blue-300" href="{{ route('tenant.admin.orders.index', absolute: false) }}">Retour aux commandes</a>
        @if (session('status'))
            <p role="status" class="rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-emerald-900">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <section role="alert" class="rounded-xl border border-red-300 bg-red-50 p-4 text-sm text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100">
                <h2 class="font-semibold">Vérifiez les champs signalés</h2>
                <ul class="mt-2 list-disc space-y-1 pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </section>
        @endif
        <header class="aydra-order-card flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div class="space-y-2">
                <h1 class="aydra-order-heading aydra-order-number text-2xl font-bold tracking-tight sm:text-3xl">Commande #{{ $record->number }}</h1>
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span class="rounded-full border border-slate-300 bg-slate-100 px-3 py-1 font-medium dark:border-slate-600 dark:bg-slate-800">{{ Labels::orderStatus($record->commercial_status, $record->shipment_status, (bool) $record->cancelled_at) }}</span>
                    <span class="text-slate-600 dark:text-slate-300">{{ Labels::label(Labels::TYPES, $record->order_type) }} · {{ Labels::label(Labels::CHANNELS, $record->channel) }}</span>
                    <span class="text-slate-500 dark:text-slate-400">{{ $record->created_at }}</span>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                @if ($revisions->isNotEmpty())
                    <span class="text-sm text-slate-600 dark:text-slate-300">Révision {{ $revision?->revision_number ?? '—' }}</span>
                @endif
                <a class="inline-flex items-center rounded-md border border-slate-400 px-4 py-2 text-sm font-medium hover:bg-slate-100 dark:border-slate-600 dark:hover:bg-slate-800" href="{{ route('tenant.admin.orders.index', absolute: false) }}">Commandes</a>
            </div>
        </header>
        @if ($hasPossibleDuplicate)
            <p class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100">À vérifier : une commande identique a été reçue récemment dans cette boutique. Cette alerte ne bloque pas la commande.</p>
        @endif
            @if ($snapshot !== null && $isCurrentRevision && $record->cancelled_at === null && (int) $record->commercial_status === 1 && $record->confirmed_revision_id === null && $canConfirm)
                <a class="mt-3 inline-flex rounded-lg border border-amber-500 px-4 py-2 text-sm font-medium text-amber-900 dark:text-amber-200" href="#order-delivery">Modifier la livraison</a>
            @endif
        @if ($record->data_policy_version === 'TEST-ONLY')
            <p class="inline-block rounded bg-amber-100 px-3 py-1 text-sm text-amber-900">Commande fictive de test</p>
        @endif
        @if ($record->cancelled_at && $record->cancellation_reason)
            <p class="rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-900 dark:border-red-800 dark:bg-red-950 dark:text-red-100">Motif d’annulation : {{ $record->cancellation_reason }}</p>
        @endif

        @if ($revisions->isNotEmpty())
            <nav aria-label="Versions de la commande" class="aydra-order-card flex flex-wrap items-center gap-2 text-sm">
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
            <div class="aydra-order-dashboard">
            <div class="aydra-order-overview">
                <section class="aydra-order-card aydra-order-client">
                    <h2 class="mb-3 text-lg font-semibold">Client</h2>
                    <dl class="space-y-2 text-sm">
                        <div><dt class="font-medium">Nom</dt><dd>{{ trim(($snapshot->recipient_first_name ?? '').' '.($snapshot->recipient_last_name ?? '')) }}</dd></div>
                        <div><dt class="font-medium">Téléphone</dt><dd>{{ $snapshot->phone }}</dd></div>
                        @if ($snapshot->secondary_phone)<div><dt class="font-medium">Téléphone 2</dt><dd>{{ $snapshot->secondary_phone }}</dd></div>@endif
                        @if ($snapshot->email)<div><dt class="font-medium">E-mail</dt><dd>{{ $snapshot->email }}</dd></div>@endif
                    </dl>
                </section>
                <section class="aydra-order-card aydra-order-delivery-summary">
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

            <section class="aydra-order-card aydra-order-items space-y-3">
                <h2 class="text-lg font-semibold">Articles</h2>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead><tr><th class="py-2">Produit</th><th>Quantité</th><th>Prix unitaire</th><th>Total</th></tr></thead>
                        <tbody>
                            @forelse ($items as $item)
                                <tr class="border-t border-slate-200 dark:border-slate-700">
                                    <td class="py-3">{{ $item->product_name }} · {{ $item->variant_name }}<div class="text-xs">SKU {{ $item->sku }}</div><div class="mt-1 text-xs text-slate-600 dark:text-slate-300">Stock non réservé : {{ max(0, (int) $item->physical_stock - (int) $item->reserved_stock) }}</div>
                                        @if ($item->options_snapshot)
                                            @foreach (\Illuminate\Support\Arr::dot((array) json_decode($item->options_snapshot, true)) as $option => $value)
                                                @if (is_scalar($value))<div class="text-xs">{{ $option }} · {{ $value }}</div>@endif
                                            @endforeach
                                        @endif
                                        @if ($item->customization_text)<div class="whitespace-pre-line text-xs">{{ $item->customization_text }}</div>@endif
                                        @if ($canChangeVariant && (int) $item->reservation_status === 1)
                                            <details class="aydra-order-disclosure mt-3" @if ($errors->has('variant_uuid') && old('item_uuid') === $item->uuid) open @endif>
                                            <summary>Changer la variante</summary>
                                            <form method="POST" action="{{ route('tenant.admin.orders.items.variant', ['order' => $record->uuid, 'item' => $item->uuid], false) }}" class="space-y-2">
                                                @csrf
                                                <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                                                <input type="hidden" name="revision_uuid" value="{{ $revision->uuid }}">
                                                <input type="hidden" name="item_uuid" value="{{ $item->uuid }}">
                                                <label class="block text-xs font-medium">Variante
                                                    <select name="variant_uuid" required class="mt-1 block w-full rounded-lg border bg-transparent p-2 text-sm">
                                                        @php($availableVariants = $variantOptionsByProduct->get($item->product_id, collect()))
                                                        @if (! $availableVariants->contains('uuid', $item->variant_uuid))
                                                            <option value="" selected disabled>Choisir une variante disponible</option>
                                                        @endif
                                                        @foreach ($availableVariants as $variantOption)
                                                            @php($available = (int) $variantOption->physical_stock - (int) $variantOption->reserved_stock + ((int) $variantOption->id === (int) $item->variant_id ? (int) $item->quantity : 0))
                                                            <option value="{{ $variantOption->uuid }}" @selected((old('item_uuid') === $item->uuid ? old('variant_uuid') : $item->variant_uuid) === $variantOption->uuid) @disabled($variantOption->uuid !== $item->variant_uuid && $available < (int) $item->quantity)>
                                                                {{ $variantOption->label }} · SKU {{ $variantOption->sku }} · {{ max(0, $available) }} disponible(s)
                                                            </option>
                                                        @endforeach
                                                    </select>
                                                </label>
                                                @error('variant_uuid')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                                                <button type="submit" class="rounded-lg border border-blue-600 px-3 py-2 text-sm font-medium text-blue-700 dark:text-blue-300">Enregistrer la variante</button>
                                            </form>
                                            </details>
                                        @endif
                                        @if ($canReplaceOrderProduct && (int) $item->reservation_status === 1)
                                            <details class="aydra-order-disclosure mt-3" @if ($errors->has('variant_uuid') && old('item_uuid') === $item->uuid) open @endif>
                                            <summary>Remplacer le produit</summary>
                                            <form method="POST" action="{{ route('tenant.admin.orders.items.product', ['order' => $record->uuid, 'item' => $item->uuid], false) }}" class="space-y-2">
                                                @csrf
                                                <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                                                <input type="hidden" name="revision_uuid" value="{{ $revision->uuid }}">
                                                <input type="hidden" name="item_uuid" value="{{ $item->uuid }}">
                                                <label class="block text-xs font-medium">Produit et variante
                                                    <select name="variant_uuid" required class="mt-1 block w-full rounded-lg border bg-transparent p-2 text-sm">
                                                        <option value="" selected disabled>Choisir un autre produit et sa variante</option>
                                                        @foreach ($replacementOptions as $replacementOption)
                                                            @php($available = (int) $replacementOption->physical_stock - (int) $replacementOption->reserved_stock)
                                                            <option value="{{ $replacementOption->uuid }}" @selected(old('item_uuid') === $item->uuid && old('variant_uuid') === $replacementOption->uuid) @disabled((int) $replacementOption->product_id === (int) $item->product_id || $available < (int) $item->quantity)>
                                                                {{ $replacementOption->product_name }} · {{ $replacementOption->label }} · SKU {{ $replacementOption->sku }} · {{ max(0, $available) }} disponible(s)
                                                            </option>
                                                        @endforeach
                                                    </select>
                                                </label>
                                                @error('variant_uuid')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                                                <p class="text-xs text-slate-600 dark:text-slate-300">Le prix actuel de l’article est conservé ; le catalogue n’est pas modifié.</p>
                                                <button type="submit" class="rounded-lg border border-amber-700 px-3 py-2 text-sm font-medium text-amber-800 dark:text-amber-200">Remplacer le produit</button>
                                            </form>
                                            </details>
                                        @endif
                                        @if ($canChangeQuantity && (int) $item->reservation_status === 1)
                                            @php($maximumQuantity = max(1, (int) $item->physical_stock - (int) $item->reserved_stock + (int) $item->quantity))
                                            <details class="aydra-order-disclosure mt-3" @if ($errors->has('quantity') && old('item_uuid') === $item->uuid) open @endif>
                                            <summary>Modifier la quantité</summary>
                                            <form method="POST" action="{{ route('tenant.admin.orders.items.quantity', ['order' => $record->uuid, 'item' => $item->uuid], false) }}" class="space-y-2">
                                                @csrf
                                                <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                                                <input type="hidden" name="revision_uuid" value="{{ $revision->uuid }}">
                                                <input type="hidden" name="item_uuid" value="{{ $item->uuid }}">
                                                <label class="block text-xs font-medium">Quantité
                                                    <input type="number" name="quantity" min="1" max="{{ $maximumQuantity }}" value="{{ old('item_uuid') === $item->uuid ? old('quantity', $item->quantity) : $item->quantity }}" required inputmode="numeric" class="mt-1 block w-full rounded-lg border bg-transparent p-2 text-sm">
                                                </label>
                                                @error('quantity')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                                                <p class="text-xs text-slate-600 dark:text-slate-300">{{ $maximumQuantity }} unité(s) disponibles pour cette variante, réservation actuelle incluse.</p>
                                                <button type="submit" class="rounded-lg border border-emerald-700 px-3 py-2 text-sm font-medium text-emerald-800 dark:text-emerald-200">Enregistrer la quantité</button>
                                            </form>
                                            </details>
                                        @endif
                                        @if ($canChangePrice && (int) $item->reservation_status === 1)
                                            <details class="aydra-order-disclosure mt-3" @if (($errors->has('unit_price') || $errors->has('reason')) && old('item_uuid') === $item->uuid) open @endif>
                                            <summary>Modifier le prix</summary>
                                            <form method="POST" action="{{ route('tenant.admin.orders.items.price', ['order' => $record->uuid, 'item' => $item->uuid], false) }}" class="space-y-2">
                                                @csrf
                                                <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                                                <input type="hidden" name="revision_uuid" value="{{ $revision->uuid }}">
                                                <input type="hidden" name="item_uuid" value="{{ $item->uuid }}">
                                                <p class="text-xs">Catalogue : {{ number_format((float) $item->catalog_unit_price, 2, ',', ' ') }} {{ $snapshot->currency }} · prix enregistré : {{ number_format((float) $item->applied_unit_price, 2, ',', ' ') }} {{ $snapshot->currency }}</p>
                                                <label class="block text-xs font-medium">Prix négocié ({{ $snapshot->currency }})
                                                    <input type="number" name="unit_price" min="0" max="999999.99" step="0.01" value="{{ old('item_uuid') === $item->uuid ? old('unit_price', number_format((float) $item->applied_unit_price, 2, '.', '')) : number_format((float) $item->applied_unit_price, 2, '.', '') }}" required inputmode="decimal" class="mt-1 block w-full rounded-lg border bg-transparent p-2 text-sm">
                                                </label>
                                                @error('unit_price')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                                                <label class="block text-xs font-medium">Motif de l’accord
                                                    <textarea name="reason" required maxlength="500" rows="2" class="mt-1 block w-full rounded-lg border bg-transparent p-2 text-sm">{{ old('item_uuid') === $item->uuid ? old('reason', $item->price_change_reason) : $item->price_change_reason }}</textarea>
                                                </label>
                                                @error('reason')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                                                <p class="text-xs text-slate-600 dark:text-slate-300">Le prix catalogue du produit reste inchangé. Le motif et le montant sont conservés dans l’historique.</p>
                                                <button type="submit" class="rounded-lg border border-violet-700 px-3 py-2 text-sm font-medium text-violet-800 dark:text-violet-200">Enregistrer le prix négocié</button>
                                            </form>
                                            </details>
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
            </section>
            <section class="aydra-order-card aydra-order-totals">
                <h2 class="mb-3 text-lg font-semibold">Totaux</h2>
                <dl class="aydra-order-summary space-y-2 border-t border-slate-200 pt-3 text-sm dark:border-slate-700">
                    @php($carrierSnapshot = is_string($snapshot->carrier_snapshot ?? null) ? json_decode($snapshot->carrier_snapshot, true) : null)
                    <div class="flex justify-between gap-3"><dt>Transporteur choisi</dt><dd class="font-medium">{{ is_array($carrierSnapshot) ? ($carrierSnapshot['name'] ?? 'Non renseigné') : 'Non renseigné' }}</dd></div>
                    @if (is_array($carrierSnapshot['rate'] ?? null))<div class="flex justify-between gap-3"><dt>Tarif transporteur de référence</dt><dd class="font-medium">{{ $carrierSnapshot['rate']['amount'] }} {{ $carrierSnapshot['rate']['currency'] }} · indicatif</dd></div>@endif
                    @foreach (['applied_subtotal' => 'Sous-total produits', 'customer_shipping_fee' => 'Frais de livraison', 'shipping_discount' => 'Remise livraison', 'order_total' => 'Total commande', 'amount_to_collect' => 'Montant à encaisser'] as $field => $label)
                        <div class="flex justify-between gap-3"><dt>{{ $label }}</dt><dd class="font-medium">{{ $snapshot->{$field} === null ? 'À confirmer' : number_format((float) $snapshot->{$field}, 2, ',', ' ').' '.$snapshot->currency }}</dd></div>
                    @endforeach
                </dl>
            </section>

            @if ($isCurrentRevision && $record->cancelled_at === null && (int) $record->commercial_status === 1 && $record->confirmed_revision_id === null)
                <section id="order-actions" class="aydra-order-card aydra-order-decision space-y-4">
                    <h2 class="text-lg font-semibold">Actions disponibles</h2>
                @if ($canConfirm)
                        <form id="order-delivery" method="POST" action="{{ route('tenant.admin.orders.delivery', $record->uuid, false) }}" class="space-y-4 rounded-xl border border-amber-200 p-5 dark:border-amber-900">
                            @csrf
                            <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                            <input type="hidden" name="revision_uuid" value="{{ $revision->uuid }}">
                            <h2 class="text-lg font-semibold">{{ $snapshot->order_total === null ? 'Définir la livraison' : 'Modifier la livraison avant validation' }}</h2>
                            <p class="text-sm">Après avoir contacté le client, choisissez une solution disponible. Chaque changement enregistré crée une nouvelle version de la commande.</p>
                            <label class="block text-sm">Organisation de la livraison
                                <select name="delivery_source" required class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                                    <option value="carrier" @selected($deliverySource === 'carrier')>Transporteur sélectionné</option>
                                    @if ($shopDeliveryRate !== null)
                                        <option value="shop" @selected($deliverySource === 'shop')>Livraison assurée par la boutique</option>
                                    @endif
                                    @if ($privateCouriers->isNotEmpty())
                                        <option value="private_courier" @selected($deliverySource === 'private_courier')>Livreur privé de la boutique</option>
                                    @endif
                                </select>
                            </label>
                            @if ($privateCouriers->isNotEmpty())
                                <label class="block text-sm">Livreur privé
                                    <select name="private_courier_uuid" class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                                        <option value="">Choisir un livreur actif</option>
                                        @foreach ($privateCouriers as $courier)
                                            <option value="{{ $courier->uuid }}" @selected($deliverySource === 'private_courier' && $snapshot->carrier_uuid === $courier->uuid)>{{ trim(($courier->first_name ?? '').' '.($courier->last_name ?? '')) ?: $courier->name }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            @endif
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
                                <p class="rounded-lg bg-zinc-50 p-3 text-sm dark:bg-zinc-800">Tarif de la boutique vérifié pour cette zone : {{ $shopDeliveryRate['amount'] }} {{ $shopDeliveryRate['currency'] }}.</p>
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
                            @if ($deliverySource === 'private_courier')
                                <label class="block text-sm">Frais privés convenus avec le client ({{ $snapshot->currency }})
                                    <input name="customer_shipping_fee" type="number" min="0" max="999999.99" step="0.01" value="{{ $snapshot->customer_shipping_fee }}" required class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                                </label>
                            @else
                                <p class="text-sm">Le tarif d’une entreprise externe ou de la boutique vient de la grille active. Sans tarif vérifié, la livraison ne pourra pas être enregistrée.</p>
                            @endif
                            <button type="submit" class="rounded-lg bg-amber-700 px-4 py-2 font-medium text-white">Enregistrer la livraison</button>
                        </form>
                    @if ($snapshot->order_total !== null)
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

        <section class="aydra-order-card aydra-order-shipment">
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
                <div class="mt-4 border-t pt-3">
                    <h3 class="font-semibold">Historique du colis</h3>
                    <ul class="mt-2 space-y-2 text-sm">
                        @forelse ($shipmentEvents as $event)
                            <li class="border-t pt-2">{{ $event->observed_at }} · {{ trim(($event->first_name ?? '').' '.($event->last_name ?? '')) ?: 'Système' }} · {{ $event->event_type }}@if ($event->reason) — {{ $event->reason }}@endif</li>
                        @empty
                            <li>Aucun événement de livraison.</li>
                        @endforelse
                    </ul>
                </div>
            @else
                <p class="text-sm">Aucune expédition enregistrée.</p>
            @endif
            @if ($canAssignCourier && $isCurrentRevision && (int) $record->confirmed_revision_id === (int) $revision?->id
                && $record->cancelled_at === null && $deliverySource === 'private_courier' && $privateCouriers->isNotEmpty()
                && ($shipment === null || (int) $shipment->status <= 2 || (int) $shipment->status === 8))
                <form method="POST" action="{{ route('tenant.admin.orders.delivery.assign', $record->uuid, false) }}" class="mt-5 space-y-3 rounded-xl border border-indigo-200 p-4 dark:border-indigo-900">
                    @csrf
                    <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                    <input type="hidden" name="revision_uuid" value="{{ $revision->uuid }}">
                    <h3 class="font-semibold">{{ $shipment ? 'Réattribuer le colis' : 'Attribuer le colis' }}</h3>
                    <label class="block text-sm">Livreur actif
                        <select name="courier_uuid" required class="mt-1 block w-full rounded-lg border bg-transparent p-2">
                            <option value="">Choisir un livreur</option>
                            @foreach ($privateCouriers as $courier)
                                <option value="{{ $courier->uuid }}" @selected($shipment?->provider_uuid === $courier->uuid)>{{ trim(($courier->first_name ?? '').' '.($courier->last_name ?? '')) ?: $courier->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button type="submit" class="rounded-lg bg-indigo-700 px-4 py-2 font-medium text-white">{{ $shipment ? 'Réattribuer' : 'Attribuer' }}</button>
                </form>
            @endif
            @if ($shipment && $shipmentState && $canAssignCourier)
                @if ((int) $shipment->status === 11)
                    <form method="POST" action="{{ route('tenant.admin.orders.delivery.action', $record->uuid, false) }}" class="mt-4 rounded-xl border p-4">
                        @csrf
                        <input type="hidden" name="shipment_uuid" value="{{ $shipment->uuid }}">
                        <input type="hidden" name="expected_state" value="{{ $shipmentState }}">
                        <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                        <input type="hidden" name="action" value="return">
                        <p class="mb-3 text-sm">Le livreur a signalé un échec. Confirmez le retour physique avant toute nouvelle tentative.</p>
                        <button type="submit" class="rounded-lg border px-4 py-2">Colis retourné vers la boutique</button>
                    </form>
                @elseif ((int) $shipment->status === 7)
                    <form method="POST" action="{{ route('tenant.admin.orders.delivery.action', $record->uuid, false) }}" class="mt-4 rounded-xl border p-4">
                        @csrf
                        <input type="hidden" name="shipment_uuid" value="{{ $shipment->uuid }}">
                        <input type="hidden" name="expected_state" value="{{ $shipmentState }}">
                        <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                        <input type="hidden" name="action" value="returned">
                        <p class="mb-3 text-sm">Confirmez uniquement après réception physique du colis. Le stock ne sera pas réintégré automatiquement.</p>
                        <button type="submit" class="rounded-lg border px-4 py-2">Confirmer le retour reçu</button>
                    </form>
                @elseif ((int) $shipment->status === 8 && $privateCouriers->isNotEmpty())
                    @if ((int) $record->commercial_status === 2 && (int) $record->confirmed_revision_id === (int) $revision?->id)
                        <form method="POST" action="{{ route('tenant.admin.orders.delivery.action', $record->uuid, false) }}" class="mt-4 space-y-3 rounded-xl border p-4">
                            @csrf
                            <input type="hidden" name="shipment_uuid" value="{{ $shipment->uuid }}">
                            <input type="hidden" name="expected_state" value="{{ $shipmentState }}">
                            <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                            <input type="hidden" name="action" value="reopen">
                            <label class="block text-sm">Motif de réouverture<textarea name="reason" required maxlength="2000" rows="2" class="mt-1 block w-full rounded-lg border bg-transparent p-2"></textarea></label>
                            <p class="text-sm">La commande repasse en attente de validation. Vous pourrez modifier ses articles et confirmer une nouvelle expédition.</p>
                            <button type="submit" class="rounded-lg border px-4 py-2">Rouvrir pour modifier</button>
                        </form>
                    @endif
                    @if ((int) $record->commercial_status === 2 && (int) $record->confirmed_revision_id === (int) $revision?->id)
                    <form method="POST" action="{{ route('tenant.admin.orders.delivery.action', $record->uuid, false) }}" class="mt-4 space-y-3 rounded-xl border p-4">
                        @csrf
                        <input type="hidden" name="shipment_uuid" value="{{ $shipment->uuid }}">
                        <input type="hidden" name="expected_state" value="{{ $shipmentState }}">
                        <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                        <input type="hidden" name="action" value="retry">
                        <p class="text-sm">Le colis est revenu. Choisissez un livreur pour une nouvelle tentative. L’historique précédent est conservé.</p>
                        <select name="courier_uuid" required class="block w-full rounded-lg border bg-transparent p-2">
                            @foreach ($privateCouriers as $courier)
                                <option value="{{ $courier->uuid }}">{{ trim(($courier->first_name ?? '').' '.($courier->last_name ?? '')) ?: $courier->name }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="rounded-lg bg-indigo-700 px-4 py-2 text-white">Nouvelle tentative</button>
                    </form>
                    @endif
                @endif
            @endif
            @if ($shipment && $shipmentState && $canCorrectDelivery && in_array((int) $shipment->status, [2, 5, 11], true))
                <form method="POST" action="{{ route('tenant.admin.orders.delivery.action', $record->uuid, false) }}" class="mt-4 space-y-3 rounded-xl border border-amber-300 p-4 dark:border-amber-700">
                    @csrf
                    <input type="hidden" name="shipment_uuid" value="{{ $shipment->uuid }}">
                    <input type="hidden" name="expected_state" value="{{ $shipmentState }}">
                    <input type="hidden" name="expected_version" value="{{ $record->lock_version }}">
                    <p class="font-semibold">Correction exceptionnelle — l’action sera attribuée au commerçant.</p>
                    <label class="block text-sm">Motif obligatoire<textarea name="reason" required maxlength="2000" rows="2" class="mt-1 block w-full rounded-lg border bg-transparent p-2"></textarea></label>
                    <div class="flex flex-wrap gap-2">
                        <button name="action" value="correct_delivered" class="rounded-lg bg-emerald-700 px-4 py-2 text-white">Confirmer comme livrée</button>
                        <button name="action" value="correct_failed" class="rounded-lg border border-red-600 px-4 py-2 text-red-700">Confirmer l’échec</button>
                    </div>
                </form>
            @endif
        </section>

        <section class="aydra-order-card aydra-order-history">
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
    </div>
</x-tenant::layouts.app>

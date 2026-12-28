@php
    $product = $orderForm['product'];
    $initial = $product['variants'][0];
    $multipleSelections = count($product['variants']) > 1 || $product['allows_customization'];
@endphp
<section class="space-y-5 rounded-xl border border-zinc-200 p-4" aria-label="Préparation de commande" data-order-preparation data-cart-url="{{ route('tenant.storefront.cart.add', $orderForm['product_uuid'], absolute: false) }}" data-checkout-url="{{ route('tenant.storefront.checkout.prepare', absolute: false) }}" data-cart-token="{{ csrf_token() }}" data-product-selection="{{ json_encode(['variants' => $product['variants'], 'currency' => $product['currency'], 'quote_url' => $product['quote_url'], 'max_lines' => $multipleSelections ? $orderForm['max_lines'] : 1, 'max_quantity' => $orderForm['max_quantity'], 'municipalities' => $orderForm['geography']['municipalities']], JSON_THROW_ON_ERROR) }}">
    <h2 class="text-lg font-semibold">Préparer votre commande</h2>
    <p class="text-sm text-zinc-600">Choisissez vos options et votre quantité. Ajoutez votre sélection au panier ou passez directement à la vérification de commande.</p>
    <div data-order-lines class="space-y-4">
        <section data-order-line class="space-y-3 rounded border border-zinc-200 p-3">
                <h3 data-line-title class="font-semibold">Choix du produit</h3>
                @foreach ($product['options'] as $axis)
                    <fieldset class="space-y-2" data-option-axis="{{ $axis['uuid'] }}">
                        <legend class="font-medium">{{ $axis['name'] }}</legend>
                        @if ($axis['display_type'] === 1)
                            <select aria-label="{{ $axis['name'] }}" class="w-full rounded border border-zinc-400 px-3 py-2">
                                @foreach ($axis['values'] as $value)
                                    <option value="{{ $value['uuid'] }}" @selected($initial['option_values'][$axis['uuid']] === $value['uuid'])>{{ $value['name'] }}</option>
                                @endforeach
                            </select>
                        @else
                            <div class="flex flex-wrap gap-2">
                                @foreach ($axis['values'] as $value)
                                    <label class="flex items-center gap-2 rounded border border-zinc-400 px-3 py-2 has-[:disabled]:opacity-50">
                                        <input type="radio" name="option-{{ $axis['uuid'] }}" value="{{ $value['uuid'] }}" @checked($initial['option_values'][$axis['uuid']] === $value['uuid'])>
                                        @if ($axis['display_type'] === 2 && $value['color'] !== null)
                                            <span aria-hidden="true" class="inline-block h-5 w-5 rounded-full border" style="background-color: {{ $value['color'] }}"></span>
                                        @endif
                                        {{ $value['name'] }}
                                    </label>
                                @endforeach
                            </div>
                        @endif
                    </fieldset>
                @endforeach
                <p data-variant-label aria-live="polite">{{ $initial['label'] }}</p>
                <p data-option-status role="status" class="text-sm text-zinc-600"></p>
                @if ($landingPage ?? false)
                    <p data-stock-status role="status" class="text-sm text-zinc-600">{{ $initial['available_stock'] > 0 ? 'Stock disponible : '.$initial['available_stock'] : 'Rupture de stock' }}</p>
                @endif
                @include('storefront.components.product-detail-price', ['pricedVariant' => $initial, 'currency' => $product['currency']])
                <label class="block font-medium">Quantité
                <input data-quantity type="number" min="1" max="2147483647" step="1" value="1" class="w-24 rounded border border-zinc-400 px-3 py-2"></label>
                <p>Sous-total : <strong data-subtotal>{{ $initial['price'] }} {{ $product['currency'] }}</strong></p>
                <p data-quote-status role="status" aria-live="polite"></p>
                @if ($product['allows_customization'])
                    @if ($product['customization_instructions'])<p>{{ $product['customization_instructions'] }}</p>@endif
                    <label class="grid gap-1">Instructions de personnalisation *<textarea data-customization required maxlength="4000" autocomplete="off" class="rounded border px-3 py-2" placeholder="Décrivez votre personnalisation"></textarea></label>
                @endif
                @if ($cartEnabled ?? true)
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <button type="button" data-cart-add disabled class="min-h-11 rounded-lg bg-zinc-900 px-4 py-2 font-semibold text-white focus-visible:outline-2 disabled:cursor-not-allowed disabled:opacity-50">Ajouter au panier</button>
                        <button type="button" data-cart-checkout disabled class="min-h-11 rounded-lg bg-indigo-700 px-4 py-2 font-semibold text-white focus-visible:outline-2 disabled:cursor-not-allowed disabled:opacity-50">Ajouter et passer commande</button>
                    </div>
                    <p data-cart-message role="status" aria-live="polite"></p>
                @endif
                <button type="button" data-remove-line hidden disabled class="text-sm underline disabled:opacity-50">Supprimer cette sélection</button>
        </section>
    </div>
    <button data-add-line type="button" @if (! $multipleSelections) hidden @endif disabled class="rounded border px-3 py-2 disabled:opacity-50">Ajouter une autre sélection</button>
    <p data-order-total-row hidden aria-live="polite">Sous-total général : <strong data-order-total>{{ $initial['price'] }} {{ $product['currency'] }}</strong></p>
    @if ($cartEnabled ?? true)
        <a data-cart-view class="inline-flex font-medium underline underline-offset-4" href="{{ route('tenant.storefront.cart', absolute: false) }}">Voir mon panier</a>
    @else
        <span data-cart-view class="text-sm text-zinc-600">Panier indisponible en prévisualisation.</span>
    @endif
    <fieldset hidden disabled data-contact-fields class="hidden">
        <legend class="font-medium">Coordonnées de livraison (démonstration)</legend>
        <label class="grid gap-1">Nom *<input type="text" data-contact="last_name" maxlength="100" required autocomplete="off" class="rounded border px-3 py-2"></label>
        <label class="grid gap-1">Prénom *<input type="text" data-contact="first_name" maxlength="100" required autocomplete="off" class="rounded border px-3 py-2"></label>
        <label class="grid gap-1 sm:col-span-2">Téléphone *<input type="tel" data-contact="phone" maxlength="255" required autocomplete="off" class="rounded border px-3 py-2"></label>
        <label class="grid gap-1">Wilaya *<select data-province required class="rounded border px-3 py-2"><option value="">Sélectionner une wilaya</option>@foreach ($orderForm['geography']['provinces'] as $province)<option value="{{ $province['uuid'] }}">{{ $province['name_fr'] }}</option>@endforeach</select></label>
        <label class="grid gap-1">Commune *<select data-municipality required class="rounded border px-3 py-2"><option value="">Sélectionner une commune</option></select></label>
        <label class="grid gap-1 sm:col-span-2">Adresse complète (facultatif)<textarea data-contact="address" maxlength="1000" autocomplete="off" class="rounded border px-3 py-2"></textarea></label>
    </fieldset>
    @unless ($landingPage ?? false)
        @if (!empty($salesTerms))
            <p class="text-sm text-zinc-600">Conditions de vente applicables : <a class="underline" href="{{ $salesTerms['url'] }}">version {{ substr($salesTerms['version'], 0, 12) }}</a>. Les conditions seront à vérifier lors de la commande.</p>
        @else
            <p class="text-sm text-zinc-600">Les conditions de vente ne sont pas encore publiées.</p>
        @endif
    @endunless
    <button type="button" hidden disabled data-order-submit class="w-full rounded bg-zinc-200 px-4 py-3 text-zinc-700">Commander</button>
    <noscript>Activez JavaScript pour sélectionner les options et ajouter un article au panier.</noscript>
</section>

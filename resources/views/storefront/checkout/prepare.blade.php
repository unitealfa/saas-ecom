<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Préparer la commande — {{ $profile['shop_name'] }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-zinc-50 text-zinc-900">
<main class="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6">
    <a class="text-sm font-medium underline" href="{{ route('tenant.storefront.cart', absolute: false) }}">Retour au panier</a>
    <div>
        <p class="text-sm text-zinc-600">{{ $profile['shop_name'] }}</p>
        <h1 class="text-3xl font-bold">{{ $review ? 'Vérifier la préparation' : 'Préparer ma commande' }}</h1>
    </div>
    <p class="rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950">
        Vérifiez votre commande avant de l’envoyer. La boutique vous contactera pour la confirmer.
    </p>
    @if ($errors->any())
        <div role="alert" class="rounded-lg bg-red-50 p-4 text-red-900">
            <ul class="list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif
    <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <section class="space-y-5 rounded-xl border border-zinc-200 bg-white p-5">
            @if ($review)
                <h2 class="text-xl font-semibold">Coordonnées vérifiées</h2>
                <dl class="space-y-2 text-sm">
                    <div><dt class="text-zinc-600">Destinataire</dt><dd>{{ $review['first_name'] }} {{ $review['last_name'] }}</dd></div>
                    <div><dt class="text-zinc-600">Téléphone</dt><dd>{{ $review['phone'] }}</dd></div>
                    <div><dt class="text-zinc-600">Wilaya / commune</dt><dd>
                        {{ collect($options['provinces'])->firstWhere('uuid', $review['province_uuid'])['name_fr'] ?? '' }} /
                        {{ collect($options['municipalities'][$review['province_uuid']] ?? [])->firstWhere('uuid', $review['municipality_uuid'])['name_fr'] ?? '' }}
                    </dd></div>
                    <div><dt class="text-zinc-600">Livraison</dt><dd>{{ (int) $review['delivery_mode'] === 1 ? 'À domicile' : 'En bureau' }}</dd></div>
                    <div><dt class="text-zinc-600">Livraison assurée par</dt><dd>{{ $carrierSnapshot['name'] ?? 'Indisponible' }}</dd></div>
                    @if (! empty($carrierSnapshot['rate']))
                        <div><dt class="text-zinc-600">Tarif de livraison de référence</dt><dd>{{ $carrierSnapshot['rate']['amount'] }} {{ $carrierSnapshot['rate']['currency'] }} — indicatif, les frais définitifs seront confirmés par la boutique.</dd></div>
                    @else
                        <div><dt class="text-zinc-600">Tarif de livraison de référence</dt><dd>Non renseigné pour cette zone.</dd></div>
                    @endif
                    @if ((int) $review['delivery_mode'] === 1)
                        <div><dt class="text-zinc-600">Adresse</dt><dd>{{ $review['address'] }}</dd></div>
                    @else
                        @foreach ($pickupPoints as $point)
                            @if ($point['uuid'] === $review['pickup_point_uuid'])
                                <div><dt class="text-zinc-600">Bureau</dt><dd>{{ $point['carrier'] }} · {{ $point['name'] }} — {{ $point['address'] }}</dd></div>
                                @break
                            @endif
                        @endforeach
                    @endif
                </dl>
                <p class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">Frais de livraison à confirmer par la boutique. Le total final dépendra des frais convenus avec vous.</p>
                <form method="POST" action="{{ route('tenant.storefront.checkout.submit', absolute: false) }}" class="space-y-4 border-t border-zinc-200 pt-4">@csrf
                    <input type="hidden" name="review_key" value="{{ session('checkout_review.key') }}">
                    <p class="text-sm">{{ \App\Services\Tenant\Orders\CartCheckout::NOTICE }}</p>
                    <label class="flex gap-2 text-sm"><input type="checkbox" name="acknowledge_notice" value="1" required> J’ai pris connaissance de cette information.</label>
                    <label class="flex gap-2 text-sm"><input type="checkbox" name="accept_terms" value="1" required> J’accepte les <a class="underline" href="{{ route('tenant.storefront.sales-terms', absolute: false) }}" target="_blank" rel="noopener">conditions de vente</a>.</label>
                    <button type="submit" class="rounded-lg bg-indigo-700 px-5 py-3 font-semibold text-white">Commander</button>
                </form>
                <a class="inline-flex rounded-md border px-4 py-2 font-medium" href="{{ route('tenant.storefront.checkout.prepare', absolute: false) }}">Recommencer la saisie</a>
            @else
                <h2 class="text-xl font-semibold">Coordonnées de livraison</h2>
                @if (! $customer)
                    <p class="rounded-lg bg-indigo-50 p-3 text-sm text-indigo-950">
                        Vous pouvez commander sans compte.
                        <a class="font-semibold underline" href="{{ route('tenant.storefront.customer.login', ['checkout' => 1], false) }}">Se connecter ou créer un compte</a>
                    </p>
                @endif
                <form method="GET" action="{{ route('tenant.storefront.checkout.prepare', absolute: false) }}" class="space-y-2" data-checkout-fallback>
                    <label for="province" class="block text-sm font-medium">Wilaya</label>
                    <select id="province" name="province_uuid" required class="w-full rounded-md border border-zinc-300 bg-white p-2">
                        <option value="">Choisir une wilaya</option>
                        @foreach ($options['provinces'] as $item)
                            <option value="{{ $item['uuid'] }}" @selected($province === $item['uuid'])>{{ $item['name_fr'] }}</option>
                        @endforeach
                    </select>
                    <button class="rounded-md border border-zinc-300 px-3 py-2 text-sm" type="submit">Afficher les communes</button>
                </form>
                <form method="POST" action="{{ route('tenant.storefront.checkout.review', absolute: false) }}" class="space-y-4 border-t border-zinc-200 pt-4"
                      data-checkout-address data-municipalities="{{ json_encode($options['municipalities'], JSON_THROW_ON_ERROR) }}">
                        @csrf
                        <label class="grid gap-1 text-sm font-medium">Wilaya
                            <select name="province_uuid" required data-checkout-province class="rounded-md border border-zinc-300 bg-white p-3">
                                <option value="">Choisir une wilaya</option>
                                @foreach ($options['provinces'] as $item)
                                    <option value="{{ $item['uuid'] }}" @selected($province === $item['uuid'])>{{ $item['name_fr'] }}</option>
                                @endforeach
                            </select>
                        </label>
                        @foreach (['first_name' => 'Prénom', 'last_name' => 'Nom', 'phone' => 'Téléphone'] as $field => $label)
                            <label class="grid gap-1 text-sm font-medium">{{ $label }}
                                <input name="{{ $field }}" value="{{ $input[$field] ?? '' }}" required
                                    type="{{ $field === 'phone' ? 'tel' : 'text' }}" maxlength="{{ $field === 'phone' ? 255 : 100 }}"
                                    class="rounded-md border border-zinc-300 bg-white p-2">
                            </label>
                        @endforeach
                        <label class="grid gap-1 text-sm font-medium">Commune
                            <select name="municipality_uuid" required class="rounded-md border border-zinc-300 bg-white p-2">
                                <option value="">Choisir une commune</option>
                                @foreach ($options['municipalities'][$province] ?? [] as $item)
                                    <option value="{{ $item['uuid'] }}" @selected(($input['municipality_uuid'] ?? '') === $item['uuid'])>{{ $item['name_fr'] }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm font-medium">Organisation de la livraison
                            <select name="delivery_source" required data-delivery-source class="rounded-md border border-zinc-300 bg-white p-3">
                                <option value="carrier" @selected(($input['delivery_source'] ?? 'carrier') === 'carrier')>Transporteur sélectionné par la boutique</option>
                                @if ($shopDeliveryAvailable)
                                    <option value="shop" @selected(($input['delivery_source'] ?? '') === 'shop')>Livraison assurée par la boutique</option>
                                @endif
                            </select>
                            @if ($shopDeliveryAvailable)<span class="text-xs font-normal text-zinc-600">L’option boutique est proposée uniquement pour les zones où un tarif de livraison est configuré.</span>@endif
                        </label>
                        <fieldset class="space-y-2 rounded-lg border border-zinc-200 p-3">
                            <legend class="px-1 text-sm font-semibold">Mode de livraison</legend>
                            <label class="flex items-center gap-2 text-sm"><input type="radio" name="delivery_mode" value="1" required @checked(($input['delivery_mode'] ?? '') === '1') data-delivery-mode> À domicile</label>
                            <label class="flex items-center gap-2 text-sm" data-office-delivery-option><input type="radio" name="delivery_mode" value="2" required @checked(($input['delivery_mode'] ?? '') === '2') data-delivery-mode> En bureau de transporteur</label>
                        </fieldset>
                        <label class="grid gap-1 text-sm font-medium" data-checkout-carrier-field>Transporteur
                            <select name="carrier_uuid" data-checkout-carrier class="rounded-md border border-zinc-300 bg-white p-3">
                                <option value="">Choisir un transporteur</option>
                                @foreach ($carriers as $carrier)
                                    <option value="{{ $carrier['uuid'] }}" @selected(($input['carrier_uuid'] ?? '') === $carrier['uuid'])>{{ $carrier['name'] }}</option>
                                @endforeach
                            </select>
                            @if ($carriers === [])<span class="font-normal text-amber-800">Aucun transporteur n’est actuellement proposé par la boutique.</span>@endif
                        </label>
                        <label class="grid gap-1 text-sm font-medium" data-home-address>
                            Adresse de livraison à domicile
                            <textarea name="address" rows="3" maxlength="1000" class="rounded-md border border-zinc-300 bg-white p-3">{{ $input['address'] ?? '' }}</textarea>
                        </label>
                        <label class="grid gap-1 text-sm font-medium" data-pickup-point>
                            Bureau de livraison
                            <select name="pickup_point_uuid" class="rounded-md border border-zinc-300 bg-white p-3">
                                <option value="">Choisir un bureau de la zone sélectionnée</option>
                                @foreach ($pickupPoints as $point)
                                    <option value="{{ $point['uuid'] }}" data-carrier="{{ $point['carrier_uuid'] }}" data-province="{{ $point['province_uuid'] }}" data-municipality="{{ $point['municipality_uuid'] ?? '' }}" @selected(($input['pickup_point_uuid'] ?? '') === $point['uuid'])>{{ $point['carrier'] }} · {{ $point['name'] }} — {{ $point['address'] }} ({{ $point['province'] }}{{ $point['municipality'] ? ' / '.$point['municipality'] : '' }})</option>
                                @endforeach
                            </select>
                            @if ($pickupPoints === [])
                                <span class="text-sm font-normal text-zinc-600">Aucun bureau actif n’est disponible pour le moment.</span>
                            @endif
                        </label>
                        @if (! $customer)
                            <label class="grid gap-1 text-sm font-medium">E-mail (facultatif)
                                <input type="email" name="email" maxlength="255" autocomplete="email" value="{{ $input['email'] ?? '' }}" class="rounded-md border border-zinc-300 bg-white p-3">
                            </label>
                        @endif
                        <button type="submit" class="w-full rounded-lg bg-zinc-900 px-4 py-3 font-semibold text-white focus-visible:outline-2">Vérifier ma commande</button>
                    </form>
            @endif
        </section>
        <aside class="space-y-3 rounded-xl border border-zinc-200 bg-white p-5">
            <h2 class="text-xl font-semibold">Votre panier</h2>
            @foreach ($basket['lines'] as $line)
                <div class="flex justify-between gap-3 border-b border-zinc-100 pb-2 text-sm">
                    <span>{{ $line['name'] }} × {{ $line['quantity'] }}</span>
                    <span>{{ $line['quote']['subtotal'] }} {{ $profile['currency'] ?? 'DZD' }}</span>
                </div>
            @endforeach
            <p class="font-semibold">Sous-total {{ $basket['total'] }} {{ $profile['currency'] ?? 'DZD' }}</p>
            <p class="text-sm text-zinc-700">Frais de livraison à confirmer par la boutique.</p>
            <p class="text-xs text-zinc-600">Le sous-total des produits est affiché ci-dessus. Le total final dépendra des frais de livraison convenus avec la boutique.</p>
        </aside>
    </div>
</main>
</body>
</html>

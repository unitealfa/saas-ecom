@php
    $registry = app(\App\Services\Tenant\Storefront\TemplateRegistry::class);
    $header = $registry->forDisplay('header', $templates['header'] ?? 'classic');
    $footer = $registry->forDisplay('footer', $templates['footer'] ?? 'classic');
    $data = ['profile' => $profile, 'categories' => $categories];
@endphp
<!doctype html>
<html lang="{{ $profile['locale'] ?? 'fr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $product['name'] }} — {{ $profile['shop_name'] }}</title>
    @if (! empty($profile['favicon_url']))<link rel="icon" href="{{ $profile['favicon_url'] }}">@endif
    @vite(['resources/css/app.css', 'resources/js/storefront/product-selection.js'])
</head>
<body class="min-h-screen bg-white text-zinc-900">
    @include($header['view'], ['data' => $data, 'template' => $header])
    <main class="mx-auto grid max-w-6xl gap-8 px-4 py-10 md:grid-cols-2">
        <div class="grid gap-4" data-product-gallery>
            @forelse ($product['images'] as $image)
                <img src="{{ $image['url'] }}" alt="{{ $image['alt'] }}" data-variant-image="{{ $image['variant_uuid'] ?? '' }}" class="w-full rounded-lg object-contain" loading="lazy">
            @empty
                <img src="/images/storefront/product-placeholder.svg" alt="Image du produit indisponible" class="w-full rounded-lg object-contain">
            @endforelse
        </div>
        <div class="space-y-4">
            @if ($product['brand'])<p>{{ $product['brand'] }}</p>@endif
            <h1 class="text-3xl font-semibold">{{ $product['name'] }}</h1>
            <section data-product-price-summary aria-label="Prix de la sélection principale">
                <p class="mb-1 text-sm text-zinc-600">Prix unitaire de la sélection principale</p>
                @include('storefront.components.product-detail-price', ['pricedVariant' => $product['variants'][0], 'currency' => $product['currency']])
            </section>
            @if ($product['short_description'])<p>{{ $product['short_description'] }}</p>@endif
            @if ($product['description'])<p class="whitespace-pre-line">{{ $product['description'] }}</p>@endif
            @include('storefront.components.order-preparation', ['orderForm' => $orderForm])
            <a class="underline" href="{{ $product['reviews_url'] }}">Voir les avis</a>
            <p><button type="button" disabled class="rounded bg-zinc-200 px-4 py-2 text-zinc-700">Ajouter au panier</button></p>
            <p>La prise de commande n’est pas encore disponible.</p>
        </div>
    </main>
    @include($footer['view'], ['data' => $data, 'template' => $footer])
</body>
</html>

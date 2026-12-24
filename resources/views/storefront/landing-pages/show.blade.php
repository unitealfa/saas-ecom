@php
    $draft = $preview && is_array($page->content['draft'] ?? null) ? $page->content['draft'] : [];
    $renderTitle = $draft['title'] ?? $page->title;
    $renderMetaTitle = $draft['meta_title'] ?? $page->meta_title;
    $renderMetaDescription = $draft['meta_description'] ?? $page->meta_description;
    $renderIndexable = $draft['indexable'] ?? $page->indexable;
@endphp
<!doctype html>
<html lang="{{ $profile['locale'] ?? 'fr' }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $renderMetaTitle ?: $renderTitle }} — {{ $profile['shop_name'] }}</title>
    <meta name="description" content="{{ $renderMetaDescription }}">
    @if (!$renderIndexable || $preview)<meta name="robots" content="noindex,nofollow">@endif
    <link rel="canonical" href="{{ route('tenant.storefront.landing', $page->slug) }}">
    @if (!$preview)
        <meta property="og:type" content="website">
        <meta property="og:title" content="{{ $renderMetaTitle ?: $renderTitle }}">
        <meta property="og:description" content="{{ $renderMetaDescription }}">
        <meta property="og:url" content="{{ route('tenant.storefront.landing', $page->slug) }}">
        @if ($socialImage !== null)<meta property="og:image" content="{{ url($socialImage) }}">@endif
    @endif
    @if (!empty($profile['favicon_url']))<link rel="icon" href="{{ $profile['favicon_url'] }}">@endif
    @vite(['resources/css/app.css', 'resources/js/storefront/product-selection.js'])
    @if ($segments['css'] !== '')<style>{{ $segments['css'] }}</style>@endif
    @if ($segments['form_html'] !== '')
        <style>
            .aydra-order-custom .lp-order-field{display:grid;gap:.25rem}
            .aydra-order-custom .lp-order-input{box-sizing:border-box;min-width:0;max-width:100%;padding:.5rem;border:1px solid #a1a1aa;border-radius:.375rem}
            .aydra-order-custom .lp-order-option-label{display:flex;align-items:center;gap:.5rem}
            .aydra-order-custom .lp-order-swatch{display:inline-block;width:1.25rem;height:1.25rem;border:1px solid #a1a1aa;border-radius:50%}
            .aydra-order-custom .lp-order-button{padding:.5rem .75rem;border:1px solid #a1a1aa;border-radius:.375rem}
            .aydra-order-custom .lp-order-submit:disabled{cursor:not-allowed}
            .aydra-order-custom [hidden]{display:none!important}
        </style>
        @if ($segments['form_css'] !== '')<style>{{ $segments['form_css'] }}</style>@endif
    @endif
</head>
<body class="min-h-screen bg-white text-zinc-900">
    @unless ($preview)
        <nav aria-label="Panier de la boutique" class="{{ ($cartHeaderStyle['colour'] ?? 'light') === 'dark' ? 'bg-zinc-900 text-white' : 'bg-white text-zinc-900' }}">
            <div class="mx-auto {{ ($cartHeaderStyle['width'] ?? 'wide') === 'narrow' ? 'max-w-4xl' : 'max-w-7xl' }} flex justify-end px-4 py-2">
                @include('storefront.components.cart-link', ['cartStyle' => $cartHeaderStyle])
            </div>
        </nav>
    @endunless
    <main class="min-w-0" data-landing-page>
        <h1 class="sr-only">{{ $renderTitle }}</h1>
        <div class="aydra-landing-content flow-root isolate min-w-0 overflow-hidden">{!! $segments['before'] !!}</div>
        <div id="aydra-order-form" class="{{ $segments['form_html'] !== '' ? 'mx-auto w-full min-w-0 flow-root isolate overflow-hidden py-4' : 'mx-auto w-full max-w-3xl space-y-5 px-4 py-8 sm:px-6' }}">
            @if ($orderForm !== null)
                @if ($segments['form_html'] !== '')
                    @if ($preview)<p class="mx-auto max-w-3xl px-4 py-3 text-sm text-zinc-700" role="note">Prévisualisation de la page. L’ajout au panier est désactivé.</p>@endif
                    {!! app(\App\Services\Tenant\Storefront\LandingOrderLayout::class)->render($segments['form_html'], view('storefront.components.order-preparation', ['orderForm' => $orderForm, 'landingPage' => true, 'cartEnabled' => ! $preview])->render()) !!}
                    <noscript>Activez JavaScript pour modifier les sélections et consulter les prix. Aucune commande ne peut être envoyée.</noscript>
                @else
                    <h2 class="text-2xl font-semibold">{{ $product['name'] }}</h2>
                    @include('storefront.components.order-preparation', ['orderForm' => $orderForm, 'landingPage' => true, 'cartEnabled' => ! $preview])
                @endif
            @else
                <p class="rounded-lg border p-4">Le formulaire sera disponible lorsque le produit sera publié et accessible.</p>
            @endif
        </div>
        <div class="aydra-landing-content flow-root isolate min-w-0 overflow-hidden">{!! $segments['after'] !!}</div>
    </main>
</body>
</html>

@php
    $registry = app(\App\Services\Tenant\Storefront\TemplateRegistry::class);
    $headerTemplate = $registry->forDisplay('header', $templates['header'] ?? 'classic');
    $footerTemplate = $registry->forDisplay('footer', $templates['footer'] ?? 'classic');
    $cartLayout = $cartTemplate['style']['cart_layout'];
    $cartWidth = $cartTemplate['style']['width'] === 'narrow' ? 'max-w-3xl' : 'max-w-6xl';
@endphp
<!doctype html>
<html lang="{{ $data['profile']['locale'] ?? 'fr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mon panier — {{ $data['profile']['shop_name'] }}</title>
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-zinc-50 text-zinc-900">
    @include($headerTemplate['view'], ['data' => $data, 'template' => $headerTemplate])
    <main class="mx-auto {{ $cartWidth }} space-y-6 px-4 py-8 sm:px-6">
        <nav aria-label="Fil d’Ariane" class="flex flex-wrap items-center gap-2 text-sm text-zinc-600">
            <a class="underline" href="{{ route('tenant.home', absolute: false) }}">Accueil</a>
            <span aria-hidden="true">/</span><span aria-current="page">Mon panier</span>
        </nav>
        <div>
            <h1 class="text-3xl font-bold tracking-tight sm:text-4xl">Mon panier</h1>
            <p class="mt-1 text-sm text-zinc-600">Votre panier chez {{ $data['profile']['shop_name'] }}.</p>
        </div>
        @if (session('cart_status'))<p role="status" class="rounded-md bg-green-50 p-3 text-green-900">{{ session('cart_status') }}</p>@endif
        @if ($errors->any())<p role="alert" class="rounded-md bg-red-50 p-3 text-red-900">{{ $errors->first() }}</p>@endif
        @if (count($lines) === 0)
            <section class="space-y-3 rounded-xl border border-dashed border-zinc-300 bg-white p-8 text-center">
                <h2 class="text-xl font-semibold">Votre panier est vide</h2>
                <p class="text-sm text-zinc-600">Découvrez les produits de cette boutique et ajoutez vos articles.</p>
                <a href="{{ route('tenant.home', absolute: false) }}" class="inline-flex rounded-md bg-zinc-900 px-4 py-2 font-medium text-white focus-visible:outline-2">Découvrir la boutique</a>
            </section>
        @else
            <div class="{{ $cartLayout === 'sidebar' ? 'grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]' : 'space-y-5' }}">
                @foreach ($cartTemplate['sections'] as $section)
                    @if ($section === 'items')
                        @include('storefront.cart.items')
                    @elseif ($section === 'summary')
                        @include('storefront.cart.summary')
                    @endif
                @endforeach
            </div>
            <a class="inline-flex font-medium underline underline-offset-4" href="{{ route('tenant.home', absolute: false) }}">Continuer mes achats</a>
        @endif
    </main>
    @include($footerTemplate['view'], ['data' => $data, 'template' => $footerTemplate])
</body>
</html>

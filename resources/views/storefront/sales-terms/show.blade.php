@php
    $registry = app(\App\Services\Tenant\Storefront\TemplateRegistry::class);
    $header = $registry->forDisplay('header', $templates['header'] ?? 'classic');
    $footer = $registry->forDisplay('footer', $templates['footer'] ?? 'classic');
    $data = ['profile' => $profile, 'categories' => $categories];
@endphp
<!doctype html>
<html lang="{{ $profile['locale'] ?? 'fr' }}">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $page->title }} — {{ $profile['shop_name'] }}</title>
    <meta name="robots" content="noindex,nofollow">
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-screen bg-white text-zinc-900">
    @include($header['view'], ['data' => $data, 'template' => $header])
    <main class="mx-auto max-w-4xl space-y-5 px-4 py-10 sm:px-6">
        <a class="text-sm underline" href="{{ url()->previous() }}">Retour à la boutique</a>
        <h1 class="text-3xl font-semibold">{{ $page->title }}</h1>
        <p class="text-sm text-zinc-600">Version {{ substr($termsVersion, 0, 12) }}</p>
        <article class="whitespace-pre-line rounded-xl border border-zinc-200 p-5 leading-7">{{ $terms }}</article>
    </main>
    @include($footer['view'], ['data' => $data, 'template' => $footer])
</body>
</html>

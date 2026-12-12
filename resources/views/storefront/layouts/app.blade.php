@php
    $registry = app(\App\Services\Tenant\Storefront\TemplateRegistry::class);
    if (! in_array($family, ['home', 'category'], true)) {
        throw \Illuminate\Validation\ValidationException::withMessages(['template' => 'Famille de page invalide.']);
    }
    $headerTemplate = $registry->forDisplay('header', $templates['header'] ?? 'classic');
    $footerTemplate = $registry->forDisplay('footer', $templates['footer'] ?? 'classic');
    $pageTemplate = $registry->forDisplay($family, $templates['page'] ?? 'classic');
@endphp
<!doctype html>
<html lang="{{ $data['profile']['locale'] ?? 'fr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $data['profile']['shop_name'] }}</title>
    @if (! empty($data['profile']['favicon_url']))<link rel="icon" href="{{ $data['profile']['favicon_url'] }}">@endif
    @vite('resources/css/app.css')
</head>
<body class="min-h-screen bg-white text-zinc-900">
    @include($headerTemplate['view'], ['data' => $data, 'template' => $headerTemplate])
    <main id="main-content">@include($pageTemplate['view'], ['data' => $data, 'template' => $pageTemplate])</main>
    @include($footerTemplate['view'], ['data' => $data, 'template' => $footerTemplate])
</body>
</html>

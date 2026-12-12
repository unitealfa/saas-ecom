@php
    $data = $data ?? ['profile' => $profile, 'active_page' => 'home', 'categories' => [], 'images' => [], 'title' => null, 'body' => $profile['description'] ?? null];
@endphp
@include('storefront.layouts.app', ['data' => $data, 'templates' => $templates ?? [], 'family' => 'home'])

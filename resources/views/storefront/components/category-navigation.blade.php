@if (isset($category['url'], $category['name']) && is_string($category['url']) && str_starts_with($category['url'], '/') && ! str_starts_with($category['url'], '//'))
    <div>
        <a href="{{ $category['url'] }}" @if ($activePage === ($category['uuid'] ?? null)) aria-current="page" @endif>{{ $category['name'] }}</a>
        @if (! empty($category['children']))
            <details><summary>Sous-catégories de {{ $category['name'] }}</summary>
                <div class="space-y-2 ps-4">
                    @foreach ($category['children'] as $child)
                        @include('storefront.components.category-navigation', ['category' => $child, 'activePage' => $activePage])
                    @endforeach
                </div>
            </details>
        @endif
    </div>
@endif

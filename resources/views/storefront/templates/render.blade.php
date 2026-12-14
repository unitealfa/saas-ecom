@php
    $style = $template['style'];
    $width = ['narrow' => 'max-w-4xl', 'wide' => 'max-w-7xl'][$style['width']];
    $spacing = ['compact' => 'space-y-3 py-4', 'normal' => 'space-y-6 py-8', 'spacious' => 'space-y-10 py-12'][$style['spacing']];
    $alignment = ['left' => 'text-left', 'center' => 'text-center'][$style['alignment']];
    $colour = ['light' => 'bg-white text-zinc-900', 'dark' => 'bg-zinc-900 text-white'][$style['colour']];
    $grid = [1 => 'grid-cols-1', 2 => 'grid-cols-2'][$style['columns_mobile'] ?? 1].' '.[2 => 'sm:grid-cols-2', 3 => 'sm:grid-cols-3'][$style['columns_tablet'] ?? 2].' '.[2 => 'lg:grid-cols-2', 3 => 'lg:grid-cols-3', 4 => 'lg:grid-cols-4'][$style['columns'] ?? 4];
    $font = ['sans' => 'font-sans', 'serif' => 'font-serif'][$style['font'] ?? 'sans'];
    $logo = ['small' => 'h-8 w-8', 'medium' => 'h-10 w-10', 'large' => 'h-16 w-16'][$style['logo_size'] ?? 'medium'];
    $navigation = ['horizontal' => 'flex flex-wrap', 'vertical' => 'flex flex-col'][$style['navigation'] ?? 'horizontal'];
    $imageClass = ['natural' => 'h-auto w-full rounded-lg object-cover', 'square' => 'aspect-square w-full rounded-lg object-cover', 'wide' => 'aspect-video w-full rounded-lg object-cover'][$style['image_ratio'] ?? 'natural'];
    $card = ['plain' => '', 'bordered' => 'border border-zinc-200', 'shadow' => 'shadow-md'][$style['card'] ?? 'bordered'];
    $radius = ['none' => 'rounded-none', 'medium' => 'rounded-lg', 'large' => 'rounded-2xl'][$style['radius'] ?? 'medium'];
    $footerLayout = ($template['family'] === 'footer' && ($style['footer_layout'] ?? 'stack') === 'columns') ? 'grid gap-6 sm:grid-cols-2 lg:grid-cols-3' : '';
    $priceClass = ['normal' => '', 'emphasized' => 'text-lg font-bold'][$style['price_style'] ?? 'normal'];
    $logoPosition = ['left' => 'flex-row', 'right' => 'flex-row-reverse'][$style['logo_position'] ?? 'left'];
    $navigationAlignment = ['left' => 'items-start', 'center' => 'items-center justify-center'][$style['alignment']];
    $frame = ['none' => '', 'border' => 'border border-zinc-200', 'shadow' => 'shadow-md'][$style['frame'] ?? 'none'];
    $imageClass .= ' '.['auto' => '', 'small' => 'max-h-48', 'large' => 'max-h-96'][$style['image_height'] ?? 'auto'];
    $pagination = ['left' => 'justify-start', 'center' => 'justify-center', 'right' => 'justify-end'][$style['pagination_alignment'] ?? 'left'];
@endphp
@if ($template['family'] === 'header')<header>@elseif ($template['family'] === 'footer')<footer>@endif
<div class="{{ $colour }} {{ $frame }}">
    <div class="mx-auto {{ $width }} {{ $spacing }} {{ $alignment }} {{ $font }} {{ $footerLayout }} px-4">
        @foreach ($template['sections'] as $section)
            @switch($section)
                @case('brand')
                    <a href="{{ $data['home_url'] ?? route('tenant.home', absolute: false) }}" class="inline-flex {{ $logoPosition }} items-center gap-3 font-semibold">
                        @if (! empty($data['profile']['logo_url']))<img src="{{ $data['profile']['logo_url'] }}" alt="" class="{{ $logo }} object-contain">@else<span aria-hidden="true" class="{{ $logo }} grid place-items-center rounded-full bg-zinc-100 text-zinc-900">◯</span>@endif
                        {{ $data['profile']['shop_name'] }}
                    </a>
                    @break
                @case('navigation')
                    <details @if (($style['mobile_menu'] ?? 'open') === 'open') open @endif><summary class="cursor-pointer">Menu</summary>
                        <nav aria-label="Navigation principale" class="{{ $navigation }} {{ $navigationAlignment }} gap-4">
                            <a href="{{ $data['home_url'] ?? route('tenant.home', absolute: false) }}" @if (($data['active_page'] ?? 'home') === 'home') aria-current="page" @endif>Accueil</a>
                            @foreach ($data['categories'] ?? [] as $category)@include('storefront.components.category-navigation', ['category' => $category, 'activePage' => $data['active_page'] ?? 'home'])@endforeach
                        </nav>
                    </details>
                    @break
                @case('contacts')
                    @foreach (['contact_email', 'contact_phone', 'contact_whatsapp'] as $key)@if (! empty($data['profile'][$key]))<p>{{ $data['profile'][$key] }}</p>@endif @endforeach
                    @break
                @case('description')
                    @if (! empty($data['profile']['description']))<p class="whitespace-pre-line">{{ $data['profile']['description'] }}</p>@endif
                    @break
                @case('addresses')
                    @foreach ($data['profile']['addresses'] ?? [] as $address)@if (! empty($address['payload']['address']))<p>{{ $address['label'] }} : {{ $address['payload']['address'] }}</p>@endif @endforeach
                    @break
                @case('social')
                    @foreach ($data['profile']['social_links'] ?? [] as $link)
                        @php($url = $link['payload']['url'] ?? '')
                        @if (is_string($url) && in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true))<a href="{{ $url }}" rel="noopener noreferrer">{{ $link['label'] ?: ($link['payload']['network'] ?? 'Réseau social') }}</a>@endif
                    @endforeach
                    @break
                @case('admin')
                    <a href="{{ route('tenant.login', absolute: false) }}">Administrer ma boutique</a>
                    @break
                @case('title')
                    <h1 data-storefront-preview-title class="text-3xl font-semibold">{{ $data['title'] ?? ($data['category']['name'] ?? ('Bienvenue dans '.$data['profile']['shop_name'])) }}</h1>
                    @break
                @case('body')
                    <p data-storefront-preview-body class="whitespace-pre-line" @if (empty($data['body'])) hidden @endif>{{ $data['body'] ?? '' }}</p>
                    @break
                @case('images')
                    <div data-storefront-preview-images class="min-h-16">@include('storefront.components.images', ['images' => $data['images'] ?? [], 'imageClass' => $imageClass])</div>
                    @break
                @case('products')
                    @forelse ($data['products'] ?? [] as $product)
                        @if ($loop->first)<div class="grid {{ $grid }} gap-4">@endif
                        <article class="{{ $card }} {{ $radius }} p-4">
                            @include('storefront.components.images', ['images' => $product['images'] ?? [], 'imageClass' => $imageClass])
                            <h2 class="font-semibold">{{ $product['name'] }}</h2>
                            @include('storefront.components.product-price', ['product' => $product, 'priceClass' => $priceClass, 'promotionStyle' => $style])
                            @if (! empty($product['reviews_url']))<a class="mt-3 inline-block underline" href="{{ $product['reviews_url'] }}">Voir et écrire un avis</a>@endif
                        </article>
                        @if ($loop->last)</div>@endif
                    @empty
                        <p>Aucun produit dans cette catégorie pour l'instant.</p>
                    @endforelse
                    @break
                @case('pagination')
                    @if (isset($data['products']) && is_object($data['products']) && method_exists($data['products'], 'links'))<div class="flex {{ $pagination }}">{{ $data['products']->links() }}</div>@endif
                    @break
            @endswitch
        @endforeach
    </div>
</div>
@if ($template['family'] === 'header')</header>@elseif ($template['family'] === 'footer')</footer>@endif

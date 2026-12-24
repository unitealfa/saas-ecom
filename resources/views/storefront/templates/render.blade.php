@php
    $style = $template['style'];
    $socialIcons = [
        'facebook' => 'M14 21v-8h3l.5-3H14V8c0-1 .4-2 2-2h2V3.3C17 3.1 16 3 15 3c-3 0-5 1.8-5 5v2H7v3h3v8z',
        'instagram' => 'M7 2h10a5 5 0 0 1 5 5v10a5 5 0 0 1-5 5H7a5 5 0 0 1-5-5V7a5 5 0 0 1 5-5zm0 2a3 3 0 0 0-3 3v10a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3V7a3 3 0 0 0-3-3zm5 3a5 5 0 1 1 0 10 5 5 0 0 1 0-10zm0 2a3 3 0 1 0 0 6 3 3 0 0 0 0-6zm5.5-3a1.2 1.2 0 1 1 0 2.4 1.2 1.2 0 0 1 0-2.4z',
        'tiktok' => 'M14 2h3c.2 3 2 4.8 5 5v3c-2.1 0-3.7-.6-5-1.7V16a6 6 0 1 1-6-6v3a3 3 0 1 0 3 3z',
        'youtube' => 'M21.5 6.5C21 4.8 19.8 4.5 18 4.4 14.4 4.1 9.6 4.1 6 4.4 4.2 4.5 3 4.8 2.5 6.5c-.7 2.7-.7 8.3 0 11C3 19.2 4.2 19.5 6 19.6c3.6.3 8.4.3 12 0 1.8-.1 3-.4 3.5-2.1.7-2.7.7-8.3 0-11zM10 8l6 4-6 4z',
        'whatsapp' => 'M12 2a10 10 0 0 0-8.7 15L2 22l5-1.3A10 10 0 1 0 12 2zm0 2a8 8 0 1 1-4.5 14.6l-2.7.7.7-2.7A8 8 0 0 1 12 4zM8 7c-1 0-1.8 1-1.5 2.5.6 3.5 4.7 7.3 8 7.7 1.5.2 2.5-.7 2.7-1.8.1-.4-.1-.6-.4-.8l-2.5-1.2c-.3-.1-.6 0-.8.3l-.8 1c-1.5-.5-3.2-2-3.8-3.5l.8-.9c.2-.3.3-.5.1-.9L8.8 7.5C8.6 7.1 8.4 7 8 7z',
        'x' => 'M3 3h4.4l5.5 7.3L19 3h2l-7.1 8.7L22 21h-4.4l-6-8L5 21H3l7.6-9.4zM6 4.5l12.3 15h.9L6.9 4.5z',
        'linkedin' => 'M3 3h18v18H3zm3 7v8h3v-8zm1.5-4.2a1.6 1.6 0 1 0 0 3.2 1.6 1.6 0 0 0 0-3.2zM11 10v8h3v-4.4c0-1 .5-1.6 1.4-1.6s1.6.6 1.6 1.6V18h2.7v-5c0-2.1-1.1-3.2-3-3.2-1.1 0-2.1.5-2.7 1.4V10z',
        'telegram' => 'M2 10.5 21 3l-4 18-6-4.5-3 3-.5-6.3L19 6l-9.7 8.2-.3 3 1.7-1.7 5.1 3.8 3-13.5L4.5 11.5l3.2 1.1.7 1.9z',
        'snapchat' => 'M12 2c-4 0-6 3-6 7v2c0 1-.8 1.8-2 2l-1 .5c0 1.2 1.3 1.8 3 2.1l-.3 1.3c1 .8 2 .3 3.3 1.5 1 1 2 1.6 3 1.6s2-.6 3-1.6c1.3-1.2 2.3-.7 3.3-1.5l-.3-1.3c1.7-.3 3-1 3-2.1l-1-.5c-1.2-.2-2-1-2-2V9c0-4-2-7-6-7z',
        'pinterest' => 'M12 2a10 10 0 0 0-3.8 19.3l1.2-5.2c-.3-.6-.4-1.4-.4-2.1 0-2 1-3.4 2.2-3.4 1 0 1.5.7 1.5 1.6 0 1-.7 2.5-1 3.8-.3 1 .5 1.8 1.5 1.8 1.9 0 3.3-2.2 3.3-5.2 0-2.7-1.8-4.5-4.7-4.5-3.2 0-5.2 2.4-5.2 5 0 1 .3 2 1 2.6l-.5 1.6c-1.6-.7-2.4-2.6-2.4-4.6 0-4 3.4-7.4 7.7-7.4 4.3 0 7.4 3 7.4 7 0 4.4-2.5 7.4-5.8 7.4-1.3 0-2.4-.6-2.8-1.4l-.8 3.6A10 10 0 1 0 12 2z',
        'messenger' => 'M12 2C6 2 2 6 2 11.5c0 3 1.4 5.6 4 7.2V22l3.3-1.8c.9.2 1.8.3 2.7.3 6 0 10-4 10-9S18 2 12 2zM5.5 14l5-5 3.5 3 4.5-3-5 5-3.5-3z',
        'discord' => 'M5 5l4-1 .5 1.5h5L15 4l4 1c2 3 3 7 3 11-2 2-4 3-6 3l-1-2c1-.3 2-.8 3-1.5-3 1.4-9 1.4-12 0 1 .7 2 1.2 3 1.5l-1 2c-2 0-4-1-6-3 0-4 1-8 3-11zm3 5a1.6 2 0 1 0 0 4 1.6 2 0 0 0 0-4zm8 0a1.6 2 0 1 0 0 4 1.6 2 0 0 0 0-4z',
        'other' => 'M10 7l3-3a5 5 0 0 1 7 7l-3 3-1.5-1.5 3-3a3 3 0 0 0-4-4l-3 3zM14 17l-3 3a5 5 0 0 1-7-7l3-3 1.5 1.5-3 3a3 3 0 0 0 4 4l3-3zM8 14l6-6 2 2-6 6z',
        'twitter' => 'M3 3h4.4l5.5 7.3L19 3h2l-7.1 8.7L22 21h-4.4l-6-8L5 21H3l7.6-9.4zM6 4.5l12.3 15h.9L6.9 4.5z',
        'x (twitter)' => 'M3 3h4.4l5.5 7.3L19 3h2l-7.1 8.7L22 21h-4.4l-6-8L5 21H3l7.6-9.4zM6 4.5l12.3 15h.9L6.9 4.5z',
        'autre' => 'M10 7l3-3a5 5 0 0 1 7 7l-3 3-1.5-1.5 3-3a3 3 0 0 0-4-4l-3 3zM14 17l-3 3a5 5 0 0 1-7-7l3-3 1.5 1.5-3 3a3 3 0 0 0 4 4l3-3zM8 14l6-6 2 2-6 6z',
        'threads' => 'M12 2a10 10 0 1 0 0 20c5 0 8-3 8-7 0-3-2-5-5-6-.5-2-2-3-4-3-2 0-4 1-5 3l2 1c.6-1.1 1.6-2 3-2 1 0 2 .5 2.4 1.5-3.5-.2-6 1.3-6 4 0 2 1.6 3.5 3.8 3.5 2.5 0 4.1-1.8 4.1-5 1.7.7 2.7 1.7 2.7 3 0 3-2.5 5-6 5a8 8 0 1 1 7.3-11.2l1.8-.8A10 10 0 0 0 12 2zm1.3 9.5c0 2.3-.8 3.5-2.1 3.5-1 0-1.8-.6-1.8-1.5 0-1.3 1.4-2.2 3.9-2z',
    ];
    $phoneHref = static function ($value): ?string {
        if (! is_string($value) || ! preg_match('/^\+?[0-9(). -]+$/D', trim($value))) { return null; }
        $clean = preg_replace('/[^+0-9]/', '', trim($value));
        return is_string($clean) && preg_match('/^\+?[0-9]{5,15}$/D', $clean) ? 'tel:'.$clean : null;
    };
    $whatsappHref = static function ($value) use ($phoneHref): ?string {
        $phone = $phoneHref($value);
        if ($phone === null) { return null; }
        $number = substr($phone, 4);
        if (str_starts_with($number, '+')) { $number = substr($number, 1); }
        elseif (str_starts_with($number, '00')) { $number = substr($number, 2); }
        else { return null; }
        return preg_match('/^[1-9][0-9]{6,14}$/D', $number) ? 'https://wa.me/'.$number : null;
    };
    $safePublicUrl = static function ($url): bool {
        if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) { return false; }
        $parts = parse_url($url);
        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && ! empty($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass']);
    };
    $days = ['mon' => 'Lundi', 'tue' => 'Mardi', 'wed' => 'Mercredi', 'thu' => 'Jeudi', 'fri' => 'Vendredi', 'sat' => 'Samedi', 'sun' => 'Dimanche'];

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
                    @if ($template['family'] === 'header')
                        <div class="flex flex-wrap items-center justify-between gap-3">
                    @endif
                    <a href="{{ $data['home_url'] ?? route('tenant.home', absolute: false) }}" class="inline-flex {{ $logoPosition }} items-center gap-3 font-semibold">
                        @if (! empty($data['profile']['logo_url']))<img src="{{ $data['profile']['logo_url'] }}" alt="" class="{{ $logo }} object-contain">@else<span aria-hidden="true" class="{{ $logo }} grid place-items-center rounded-full bg-zinc-100 text-zinc-900">◯</span>@endif
                        {{ $data['profile']['shop_name'] }}
                    </a>
                    @if ($template['family'] === 'header')
                            @include('storefront.components.cart-link', ['cartStyle' => $style])
                        </div>
                    @endif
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
                    @if ($template['family'] === 'footer')
                        @php
                            $publicContacts = [
                                'Courriel' => $data['profile']['contact_email'] ?? null,
                                'Téléphone' => $data['profile']['contact_phone'] ?? null,
                                'WhatsApp' => $data['profile']['contact_whatsapp'] ?? null,
                            ];
                        @endphp
                        @if (array_filter($publicContacts, fn ($value) => is_string($value) && trim($value) !== ''))
                            <section class="min-w-0 space-y-2 text-sm" aria-label="Coordonnées publiques">
                                <h2 class="font-semibold">Contact</h2>
                                @foreach ($publicContacts as $label => $value)
                                    @if (is_string($value) && trim($value) !== '')
                                        @php
                                            $href = match ($label) {
                                                'Courriel' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false && ! preg_match('/[\r\n]/', $value) ? 'mailto:'.$value : null,
                                                'Téléphone' => $phoneHref($value),
                                                'WhatsApp' => $whatsappHref($value),
                                                default => null,
                                            };
                                        @endphp
                                        <p class="break-words"><span class="font-medium">{{ $label }} :</span>
                                            @if ($href)<a href="{{ $href }}" class="underline underline-offset-2" @if ($label === 'WhatsApp') target="_blank" rel="noopener noreferrer" @endif>{{ $value }}</a>@else{{ $value }}@endif
                                        </p>
                                    @endif
                                @endforeach
                            </section>
                        @endif
                    @else
                        @foreach (['contact_email', 'contact_phone', 'contact_whatsapp'] as $key)@if (! empty($data['profile'][$key]))<p>{{ $data['profile'][$key] }}</p>@endif @endforeach
                    @endif
                    @break
                @case('description')
                    @if ($template['family'] === 'footer')
                        @if (! empty($data['profile']['business_type']) || ! empty($data['profile']['description']) || ! empty($data['profile']['about']))
                            <section class="min-w-0 space-y-2 text-sm" aria-label="À propos de la boutique">
                                @if (! empty($data['profile']['business_type']))<p class="font-medium break-words">{{ $data['profile']['business_type'] }}</p>@endif
                                @if (! empty($data['profile']['description']))<p class="whitespace-pre-line break-words">{{ $data['profile']['description'] }}</p>@endif
                                @if (! empty($data['profile']['about']))<details><summary class="cursor-pointer font-medium">À propos</summary><p class="mt-2 whitespace-pre-line break-words">{{ $data['profile']['about'] }}</p></details>@endif
                            </section>
                        @endif
                    @else
                        @if (! empty($data['profile']['description']))<p class="whitespace-pre-line">{{ $data['profile']['description'] }}</p>@endif
                    @endif
                    @break
                @case('addresses')
                    @if ($template['family'] === 'footer' && ! empty($data['profile']['addresses']))
                        <section class="min-w-0 space-y-3 text-sm" aria-label="Adresses et horaires publics">
                            <h2 class="font-semibold">Nos adresses et horaires</h2>
                            @foreach ($data['profile']['addresses'] as $address)
                                @php
                                    $payload = $address['payload'] ?? [];
                                @endphp
                                <div class="space-y-1 break-words">
                                    <p class="font-medium">{{ $address['label'] }} @if (! empty($address['is_primary']))<span class="text-xs opacity-75">(Principale)</span>@endif</p>
                                    @if (! empty($payload['address']))<p class="whitespace-pre-line">{{ $payload['address'] }}</p>@endif
                                    @if (! empty($payload['postal_code']))<p>Code postal : {{ $payload['postal_code'] }}</p>@endif
                                    @if (! empty($payload['phone']))
                                        @php
                                            $locationPhone = $phoneHref($payload['phone']);
                                        @endphp
                                        <p>Téléphone : @if ($locationPhone)<a class="underline underline-offset-2" href="{{ $locationPhone }}">{{ $payload['phone'] }}</a>@else{{ $payload['phone'] }}@endif</p>
                                    @endif
                                    @php
                                        $addressMapUrl = $safePublicUrl($payload['map_url'] ?? null) ? $payload['map_url'] : null;
                                        if ($addressMapUrl === null && isset($payload['latitude'], $payload['longitude'])
                                            && is_numeric($payload['latitude']) && is_numeric($payload['longitude'])
                                            && abs((float) $payload['latitude']) <= 90 && abs((float) $payload['longitude']) <= 180) {
                                            $mapLatitude = number_format((float) $payload['latitude'], 7, '.', '');
                                            $mapLongitude = number_format((float) $payload['longitude'], 7, '.', '');
                                            $addressMapUrl = 'https://www.openstreetmap.org/?mlat='.$mapLatitude.'&mlon='.$mapLongitude.'#map=18/'.$mapLatitude.'/'.$mapLongitude;
                                        }
                                    @endphp
                                    @if ($addressMapUrl !== null)<p><a href="{{ $addressMapUrl }}" target="_blank" rel="noopener noreferrer" class="underline underline-offset-2">Voir sur la carte</a></p>@endif
                                    @php
                                        $lat = $payload['latitude'] ?? null;
                                        $lon = $payload['longitude'] ?? null;
                                        $parts = $addressMapUrl !== null ? parse_url($addressMapUrl) : false;
                                        $googleLink = is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['pass'])
                                            && in_array(strtolower($parts['host'] ?? ''), ['share.google', 'maps.app.goo.gl', 'goo.gl', 'google.com', 'www.google.com', 'maps.google.com'], true)
                                            ? $addressMapUrl : null;
                                        $hasMap = is_numeric($lat) && is_numeric($lon) && is_finite((float) $lat) && is_finite((float) $lon)
                                            && abs((float) $lat) <= 85 && abs((float) $lon) <= 180 && $googleLink === null;
                                        if ($hasMap) {
                                            $lat = (float) $lat;
                                            $lon = (float) $lon;
                                            $mapQuery = http_build_query(['bbox' => implode(',', [max(-180, $lon - 0.005), max(-85, $lat - 0.005), min(180, $lon + 0.005), min(85, $lat + 0.005)]), 'layer' => 'mapnik', 'marker' => $lat.','.$lon], '', '&', PHP_QUERY_RFC3986);
                                        }
                                    @endphp
                                    @if ($hasMap)
                                        <iframe title="Carte de {{ $address['label'] }}" src="https://www.openstreetmap.org/export/embed.html?{{ $mapQuery }}" loading="lazy" referrerpolicy="no-referrer" class="h-56 w-full rounded-xl border border-zinc-200 shadow-sm"></iframe>
                                        <a href="https://www.google.com/maps/dir/?{{ http_build_query(['api' => 1, 'destination' => $lat.','.$lon], '', '&', PHP_QUERY_RFC3986) }}" target="_blank" rel="noopener noreferrer" class="inline-flex rounded-md bg-zinc-900 px-3 py-2 text-sm font-medium text-white">Itinéraire avec Google Maps</a>
                                        <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer" class="text-xs underline">© OpenStreetMap contributors</a>
                                    @elseif ($googleLink !== null)
                                        <a href="{{ $googleLink }}" target="_blank" rel="noopener noreferrer" class="inline-flex rounded-md bg-zinc-900 px-3 py-2 text-sm font-medium text-white">Ouvrir dans Google Maps</a>
                                    @endif
                                    @if (is_array($payload['opening_hours'] ?? null) && $payload['opening_hours'] !== [])
                                        <details class="pt-1"><summary class="cursor-pointer font-medium">Horaires d’ouverture</summary>
                                            <dl class="mt-2 space-y-1">
                                                @foreach ($days as $day => $dayLabel)
                                                    @if (array_key_exists($day, $payload['opening_hours']) && is_array($payload['opening_hours'][$day]))
                                                        <div class="flex flex-wrap gap-x-2"><dt class="font-medium">{{ $dayLabel }} :</dt><dd>
                                                            @forelse ($payload['opening_hours'][$day] as $period)
                                                                @if (is_array($period) && isset($period['opens_at'], $period['closes_at']))<span class="block">{{ $period['opens_at'] }} – {{ $period['closes_at'] }}@if (! empty($period['closes_next_day'])) (lendemain)@endif</span>@endif
                                                            @empty Fermé @endforelse
                                                        </dd></div>
                                                    @endif
                                                @endforeach
                                            </dl>
                                        </details>
                                    @endif
                                </div>
                            @endforeach
                        </section>
                    @elseif ($template['family'] !== 'footer')
                        @foreach ($data['profile']['addresses'] ?? [] as $address)@if (! empty($address['payload']['address']))<p>{{ $address['label'] }} : {{ $address['payload']['address'] }}</p>@endif @endforeach
                    @endif
                    @break
                @case('social')
                    @if (! empty($data['profile']['social_links']))
                        <section class="min-w-0 space-y-2 text-sm" aria-label="Réseaux sociaux">
                            @if ($template['family'] === 'footer')<h2 class="font-semibold">Suivez-nous</h2>@endif
                            <div class="flex flex-wrap gap-2 {{ $style['alignment'] === 'center' ? 'justify-center' : '' }}">
                                @foreach ($data['profile']['social_links'] as $link)
                                    @php
                                        $url = $link['payload']['url'] ?? '';
                                    @endphp
                                    @if ($safePublicUrl($url))
                                        <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-w-0 max-w-full items-center gap-2 rounded-md border border-current px-3 py-2 hover:opacity-75 focus-visible:outline-2 focus-visible:outline-offset-2">
                                            <svg aria-hidden="true" class="size-5 shrink-0" viewBox="0 0 24 24" fill="currentColor" fill-rule="evenodd" ><path d="{{ $socialIcons[strtolower(trim((string) ($link['payload']['network'] ?? '')))] ?? $socialIcons['other'] }}" /></svg>
                                            <span class="break-all">{{ $link['label'] ?: ($link['payload']['network'] ?? 'Réseau social') }}</span>
                                        </a>
                                    @endif
                                @endforeach
                            </div>
                        </section>
                    @endif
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
                    @if ($template['family'] === 'home')
                        <div data-storefront-preview-images class="min-h-16">@include('storefront.components.images', ['images' => $data['images'] ?? [], 'imageClass' => $imageClass])</div>
                    @endif
                    @break
                @case('products')
                    @forelse ($data['products'] ?? [] as $product)
                        @if ($loop->first)<div class="grid {{ $grid }} gap-4">@endif
                        <article class="{{ $card }} {{ $radius }} p-4">
                            @if (! empty($product['url']))<a href="{{ $product['url'] }}" class="block">@endif
                                @include('storefront.components.images', ['images' => $product['images'] ?? [], 'imageClass' => $imageClass])
                                <h2 class="font-semibold">{{ $product['name'] }}</h2>
                            @if (! empty($product['url']))</a>@endif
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

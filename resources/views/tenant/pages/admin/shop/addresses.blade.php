<x-tenant::layouts.app :title="__('Adresses et horaires')" :shop-name="$shop->shop_name" :user-name="$userName">
    <div class="mx-auto w-full max-w-6xl min-w-0 space-y-6 text-black dark:text-white">
        <header class="min-w-0 rounded-[10px] border border-[#c6c6ce] bg-white dark:border-[#303030] dark:bg-[#101010]">
            <div class="flex flex-wrap items-start justify-between gap-4 p-5 sm:p-6">
                <div class="min-w-0 space-y-1">
                    <h1 class="text-2xl font-bold tracking-tight">Adresses et horaires</h1>
                    <p class="text-sm leading-5 text-[#45464e] dark:text-neutral-300">Gérez les lieux de votre boutique, leurs coordonnées et leurs horaires publics.</p>
                </div>
                <a href="{{ route('tenant.home', absolute: false) }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-2 rounded-md border border-[#c6c6ce] px-4 py-2 text-sm font-medium hover:bg-[#e7eff1] dark:border-[#303030] dark:hover:bg-[#171717]">
                    Voir la boutique <flux:icon.arrow-up-right class="size-4" />
                </a>
            </div>
            <div class="border-t border-[#c6c6ce] px-5 py-3 dark:border-[#303030] sm:px-6">
                <nav aria-label="Paramètres de la boutique" class="flex min-w-0 flex-wrap gap-1 rounded-md bg-[#e7eff1] p-1 dark:bg-[#171717]">
                    @can('view', $shop)
                        <a href="{{ route('tenant.admin.shop.profile', absolute: false) }}" class="rounded border border-transparent px-4 py-2 text-sm font-medium text-[#45464e] transition-colors hover:bg-white/70 hover:text-black dark:text-neutral-300 dark:hover:bg-[#262626] dark:hover:text-white">Profil</a>
                    @endcan
                    @can('viewAny', [\App\Models\Tenant\Shop\ShopAddress::class, $shop])
                        <a href="{{ route('tenant.admin.shop.addresses.index', absolute: false) }}" aria-current="page" class="rounded border border-[#c6c6ce] bg-white px-4 py-2 text-sm font-semibold text-black shadow-sm dark:border-[#303030] dark:bg-black dark:text-white">Adresses et horaires</a>
                    @endcan
                    @can('viewAny', [\App\Models\Tenant\Shop\ShopSocialLink::class, $shop])
                        <a href="{{ route('tenant.admin.shop.social-links.index', absolute: false) }}" class="rounded border border-transparent px-4 py-2 text-sm font-medium text-[#45464e] transition-colors hover:bg-white/70 hover:text-black dark:text-neutral-300 dark:hover:bg-[#262626] dark:hover:text-white">Réseaux sociaux</a>
                    @endcan
                </nav>
            </div>
        </header>
        @if (session('status'))
            <flux:callout>{{ session('status') }}</flux:callout>
        @endif
        @if ($errors->any())
            <div role="alert" class="rounded-md border border-red-300 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200">
                <strong>Enregistrement refusé :</strong>
                <ul class="mt-2 list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
            </div>
        @endif
        <section aria-labelledby="shop-items-title" class="min-w-0 rounded-[10px] border border-[#c6c6ce] bg-white dark:border-[#303030] dark:bg-[#101010]">
            <header class="flex flex-wrap items-center justify-between gap-3 border-b border-[#c6c6ce] dark:border-[#303030] px-5 py-4 sm:px-6">
                <div>
                    <h2 id="shop-items-title" class="text-base font-semibold">Adresses enregistrées</h2>
                    <p class="mt-1 text-sm leading-5 text-[#45464e] dark:text-neutral-300">Les lieux visibles peuvent être affichés sur votre boutique.</p>
                </div>
                <span class="rounded-full border border-[#c6c6ce] dark:border-[#303030] px-3 py-1 text-xs font-medium">{{ $items->count() }}</span>
            </header>
            @php
                $canReorder = $items->count() > 1 && $items->every(fn ($item) => auth('tenant')->user()->can('update', $item));
            @endphp
            @if ($canReorder)
                <form id="address-order" method="POST" action="{{ route('tenant.admin.shop.addresses.reorder', absolute: false) }}" class="px-5 pt-4">
                    @csrf
                    <p class="mb-2 text-sm">Glissez les adresses ou utilisez les flèches pour les classer.</p>
                    <button type="submit" class="rounded-md border px-3 py-2 text-sm">Enregistrer l’ordre</button>
                </form>
            @endif
            <div id="ordre-adresses" class="space-y-3 p-5 sm:p-6" x-data="{ dragged: null }">
                @forelse ($items as $item)
                    <div @if ($canReorder) draggable="true" x-on:dragstart="dragged = $el" x-on:dragover.prevent x-on:drop.prevent="if (dragged && dragged !== $el) $el.parentNode.insertBefore(dragged, $event.clientY > $el.getBoundingClientRect().top + $el.offsetHeight / 2 ? $el.nextElementSibling : $el); dragged = null" @endif class="flex min-w-0 flex-wrap items-center justify-between gap-4 rounded-md border border-[#c6c6ce] dark:border-[#303030] p-4 {{ $editing?->uuid === $item->uuid ? 'bg-[#e7eff1] dark:bg-[#171717]' : 'bg-white dark:bg-black' }}">
                        @if ($canReorder)
                            <input type="hidden" form="address-order" name="items[{{ $item->uuid }}]" value="{{ $tokens[$item->uuid] }}">
                            <div class="flex gap-1"><button type="button" aria-label="Monter cette adresse" x-on:click="if ($el.closest('[draggable]').previousElementSibling) $el.closest('[draggable]').parentNode.insertBefore($el.closest('[draggable]'), $el.closest('[draggable]').previousElementSibling)">↑</button><button type="button" aria-label="Descendre cette adresse" x-on:click="if ($el.closest('[draggable]').nextElementSibling) $el.closest('[draggable]').parentNode.insertBefore($el.closest('[draggable]').nextElementSibling, $el.closest('[draggable]'))">↓</button></div>
                        @endif
                        <div class="flex min-w-0 flex-1 items-start gap-3">
                            <div class="flex size-10 shrink-0 items-center justify-center rounded-md bg-[#e7eff1] dark:bg-[#171717]"><flux:icon.map-pin class="size-5" /></div>
                            <div class="min-w-0 space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <strong class="break-words text-sm font-semibold">{{ $item->label }}</strong>
                                    @if ($item->is_primary)<span class="rounded-full border border-[#c6c6ce] px-2 py-0.5 text-xs dark:border-[#303030]">Principale</span>@endif
                                    <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $item->visible ? 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-200' : 'bg-[#e7eff1] text-[#45464e] dark:bg-[#262626] dark:text-neutral-300' }}">{{ $item->visible ? 'Visible' : 'Masquée' }}</span>
                                </div>
                                <p class="break-words text-sm text-[#45464e] dark:text-neutral-300">{{ $item->payload['address'] ?? '' }}</p>
                                @if (!empty($item->payload['phone']))<p class="break-words text-xs text-[#45464e] dark:text-neutral-300">{{ $item->payload['phone'] }}</p>@endif
                            </div>
                        </div>
                        <div class="flex shrink-0 flex-wrap items-center gap-2">
                            @can('update', $item)<a class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 dark:border-[#303030] dark:hover:bg-[#171717]" href="{{ route('tenant.admin.shop.addresses.edit', $item->uuid, false) }}">Modifier</a>@endcan
                            @can('archive', $item)
                                <form method="POST" action="{{ route('tenant.admin.shop.addresses.archive', $item->uuid, false) }}" onsubmit="return confirm('Archiver cette adresse ?')">
                                    @csrf @method('DELETE')<input type="hidden" name="expected_state" value="{{ $tokens[$item->uuid] }}">
                                    <button type="submit" class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 dark:border-[#303030] dark:hover:bg-[#171717] text-red-700 dark:text-red-300">Archiver</button>
                                </form>
                            @endcan
                        </div>
                        @php
                            $lat = $item->payload['latitude'] ?? null;
                            $lon = $item->payload['longitude'] ?? null;
                            $savedMapUrl = $item->payload['map_url'] ?? null;
                            $parts = is_string($savedMapUrl) ? parse_url($savedMapUrl) : false;
                            $googleLink = is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['pass'])
                                && in_array(strtolower($parts['host'] ?? ''), ['share.google', 'maps.app.goo.gl', 'goo.gl', 'google.com', 'www.google.com', 'maps.google.com'], true)
                                ? $savedMapUrl : null;
                            $hasMap = is_numeric($lat) && is_numeric($lon) && is_finite((float) $lat) && is_finite((float) $lon)
                                && abs((float) $lat) <= 85 && abs((float) $lon) <= 180 && $googleLink === null;
                            if ($hasMap) {
                                $lat = (float) $lat;
                                $lon = (float) $lon;
                                $mapQuery = http_build_query(['bbox' => implode(',', [max(-180, $lon - 0.005), max(-85, $lat - 0.005), min(180, $lon + 0.005), min(85, $lat + 0.005)]), 'layer' => 'mapnik', 'marker' => $lat.','.$lon], '', '&', PHP_QUERY_RFC3986);
                            }
                        @endphp
                        @if ($hasMap)
                            <div class="w-full space-y-1">
                                <iframe title="Carte de {{ $item->label }}" src="https://www.openstreetmap.org/export/embed.html?{{ $mapQuery }}" loading="lazy" referrerpolicy="no-referrer" class="h-56 w-full rounded-xl border border-[#c6c6ce] shadow-sm dark:border-[#303030]"></iframe>
                                <a href="https://www.google.com/maps/dir/?{{ http_build_query(['api' => 1, 'destination' => $lat.','.$lon], '', '&', PHP_QUERY_RFC3986) }}" target="_blank" rel="noopener noreferrer" class="inline-flex rounded-md bg-black px-3 py-2 text-sm font-medium text-white dark:bg-white dark:text-black">Itinéraire avec Google Maps</a>
                                <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer" class="text-xs underline">© OpenStreetMap contributors</a>
                            </div>
                        @elseif ($googleLink !== null)
                            <a href="{{ $googleLink }}" target="_blank" rel="noopener noreferrer" class="rounded-md bg-black px-3 py-2 text-sm font-medium text-white dark:bg-white dark:text-black">Ouvrir dans Google Maps</a>
                        @endif
                    </div>
                @empty
                    <div class="rounded-md border border-dashed border-[#c6c6ce] dark:border-[#303030] px-4 py-8 text-center"><flux:icon.map-pin class="mx-auto mb-3 size-7 text-[#45464e] dark:text-neutral-300" /><p class="text-sm leading-5 text-[#45464e] dark:text-neutral-300">Aucune adresse enregistrée.</p></div>
                @endforelse
            </div>
        </section>
        @if ($editing ? auth('tenant')->user()->can('shop.addresses.update') : auth('tenant')->user()->can('shop.addresses.create'))
            <section id="shop-item-form" class="min-w-0 rounded-[10px] border border-[#c6c6ce] bg-white dark:border-[#303030] dark:bg-[#101010]">
                <header class="border-b border-[#c6c6ce] dark:border-[#303030] px-5 py-4 sm:px-6">
                    <h2 class="text-base font-semibold">{{ $editing ? 'Modifier l’adresse' : 'Ajouter une adresse' }}</h2>
                    <p class="mt-1 text-sm leading-5 text-[#45464e] dark:text-neutral-300">Renseignez les informations du lieu, puis définissez ses horaires et sa visibilité.</p>
                </header>
                @php
                    $rawAddressHours = old('opening_hours', $editing?->payload['opening_hours'] ?? null);
                    $addressHoursJson = is_string($rawAddressHours) ? $rawAddressHours : ($rawAddressHours === null ? '' : json_encode($rawAddressHours, JSON_THROW_ON_ERROR));
                    $addressLatitude = old('latitude', $editing?->payload['latitude'] ?? '');
                    $addressLongitude = old('longitude', $editing?->payload['longitude'] ?? '');
                    $addressLatitude = is_scalar($addressLatitude) ? (string) $addressLatitude : '';
                    $addressLongitude = is_scalar($addressLongitude) ? (string) $addressLongitude : '';
                    $addressPoint = $addressLatitude !== '' || $addressLongitude !== '' ? $addressLatitude.', '.$addressLongitude : '';
                    $addressDays = ['mon' => 'Lundi', 'tue' => 'Mardi', 'wed' => 'Mercredi', 'thu' => 'Jeudi', 'fri' => 'Vendredi', 'sat' => 'Samedi', 'sun' => 'Dimanche'];
                @endphp
                <form data-aydra-address-form method="POST" action="{{ $editing ? route('tenant.admin.shop.addresses.update', $editing->uuid, false) : route('tenant.admin.shop.addresses.store', absolute: false) }}" class="min-w-0 space-y-6 p-5 sm:p-6">
                    @csrf
                    @if ($editing) @method('PUT') <input type="hidden" name="expected_state" value="{{ $tokens[$editing->uuid] }}"> @endif
                    <p data-address-client-error role="alert" hidden class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200"></p>
                    <noscript><p class="rounded-md border border-red-300 p-3 text-sm text-red-700 dark:text-red-300">Activez JavaScript pour modifier les horaires et enregistrer cette adresse. Les données existantes ne sont pas modifiées.</p></noscript>
                    <section aria-labelledby="address-location-heading" class="min-w-0 space-y-4 border-t border-[#c6c6ce] pt-6 dark:border-[#303030]">
                        <div class="flex items-start gap-3">
                            <div class="flex size-9 shrink-0 items-center justify-center rounded-md bg-[#e7eff1] dark:bg-[#171717]"><flux:icon.map-pin class="size-5" /></div>
                            <div><h3 id="address-location-heading" class="text-base font-semibold">Localisation</h3><p class="text-sm text-[#45464e] dark:text-neutral-300">L’adresse officielle reste obligatoire. Le repère sur la carte est facultatif.</p></div>
                        </div>
                        <div class="grid min-w-0 grid-cols-1 gap-4 sm:grid-cols-2">
                            <label class="block min-w-0 text-sm font-medium">Wilaya <span aria-hidden="true" class="text-red-600 dark:text-red-300">*</span>
                                <select required name="province_uuid" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                                    <option value="">Choisir une wilaya</option>
                                    @foreach ($provinces as $province)
                                        <option value="{{ $province['uuid'] }}" @selected(old('province_uuid', $editing?->province_uuid ?? '') === $province['uuid'])>{{ $province['name_fr'] }}</option>
                                    @endforeach
                                </select>
                                @error('province_uuid')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                            </label>
                            <label class="block min-w-0 text-sm font-medium">Commune <span aria-hidden="true" class="text-red-600 dark:text-red-300">*</span>
                                <select required name="municipality_uuid" data-current="{{ old('municipality_uuid', $editing?->municipality_uuid ?? '') }}" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                                    <option value="">Choisir une commune</option>
                                </select>
                                <template data-municipalities-template>
                                    <select>
                                        @foreach ($provinces as $province)
                                            <optgroup data-province="{{ $province['uuid'] }}" label="{{ $province['name_fr'] }}">
                                                @foreach (($municipalitiesByProvince[$province['uuid']] ?? []) as $municipality)
                                                    <option value="{{ $municipality['uuid'] }}">{{ $municipality['name_fr'] }}</option>
                                                @endforeach
                                            </optgroup>
                                        @endforeach
                                    </select>
                                </template>
                                @error('municipality_uuid')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                            </label>
                        </div>
                        <label class="block min-w-0 text-sm font-medium">Adresse publique <span aria-hidden="true" class="text-red-600 dark:text-red-300">*</span>
                            <textarea required rows="3" name="address" maxlength="8000" autocomplete="off" placeholder="Recherchez votre adresse puis choisissez une suggestion" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">{{ old('address', $editing?->payload['address'] ?? '') }}</textarea>
                            @error('address')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                        </label>
                        <div data-address-suggestions class="space-y-1" aria-live="polite"></div>
                        <p data-address-search-status role="status" class="text-xs text-[#45464e] dark:text-neutral-300">Adresses proposées par OpenStreetMap. Choisissez un résultat pour placer votre boutique.</p>
                        <div class="min-w-0 space-y-3 rounded-lg border border-[#c6c6ce] bg-[#f2fbfd] p-4 dark:border-[#303030] dark:bg-[#171717]">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0 flex-1"><h4 class="text-sm font-semibold">Localisation</h4>
                                    <p data-point-status aria-live="polite" class="mt-1 break-words text-xs text-[#45464e] dark:text-neutral-300">Aucun point GPS sélectionné.</p>
                                </div>
                                <button data-map-load type="button" aria-expanded="false" aria-controls="aydra-address-map" class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]">Afficher la carte</button>
                            </div>
                            <p class="text-xs leading-5 text-[#45464e] dark:text-neutral-300">Vous pouvez déplacer et zoomer sur la carte, puis cliquer pour choisir le lieu. La carte OpenStreetMap se charge uniquement à votre demande et nécessite Internet.</p>
                            <div data-map-pane id="aydra-address-map" hidden class="min-w-0 space-y-2">
                                <div class="flex flex-wrap items-center gap-2">
                                    <button type="button" data-map-minus aria-label="Zoom arrière" class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]">−</button>
                                    <span data-zoom-label class="text-xs tabular-nums">Zoom</span>
                                    <button type="button" data-map-plus aria-label="Zoom avant" class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]">+</button>
                                    <button type="button" data-pan="-180,0" aria-label="Déplacer vers l’ouest" class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]">←</button>
                                    <button type="button" data-pan="0,-180" aria-label="Déplacer vers le nord" class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]">↑</button>
                                    <button type="button" data-pan="0,180" aria-label="Déplacer vers le sud" class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]">↓</button>
                                    <button type="button" data-pan="180,0" aria-label="Déplacer vers l’est" class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]">→</button>
                                    <button type="button" data-map-center class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]">Choisir le centre</button>
                                </div>
                                <div data-map-view tabindex="0" role="group" aria-label="Carte de localisation : flèches pour déplacer, plus ou moins pour zoomer, entrée pour choisir le centre" class="relative h-72 w-full cursor-crosshair touch-none overflow-hidden rounded-md border border-[#c6c6ce] bg-zinc-200 focus-visible:outline-2 focus-visible:outline-offset-2 dark:border-[#303030] dark:bg-zinc-800 sm:h-80">
                                    <div data-map-tiles aria-hidden="true" class="pointer-events-none absolute inset-0"></div>
                                    <span aria-hidden="true" class="pointer-events-none absolute left-1/2 top-1/2 z-10 -translate-x-1/2 -translate-y-1/2 text-2xl font-bold text-black [text-shadow:0_0_3px_white]">+</span>
                                    <span data-map-marker hidden aria-hidden="true" class="pointer-events-none absolute z-10 -translate-x-1/2 -translate-y-full text-red-700"><svg width="30" height="38" viewBox="0 0 30 38" fill="none"><path d="M15 37S1 20 1 15a14 14 0 1 1 28 0c0 5-14 22-14 22Z" fill="#dc2626" stroke="white" stroke-width="2"/><circle cx="15" cy="15" r="5" fill="white"/></svg></span>
                                </div>
                                <p class="text-right text-xs"><a class="underline" href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">© OpenStreetMap contributors</a></p>
                                <p data-map-status hidden role="status" class="text-xs text-[#45464e] dark:text-neutral-300"></p>
                            </div>
                            <details data-location-details @if($errors->has('map_url') || $errors->has('latitude') || $errors->has('longitude')) open @endif class="min-w-0 rounded-md border border-[#c6c6ce] bg-white p-3 dark:border-[#303030] dark:bg-black">
                                <summary class="cursor-pointer text-sm font-medium">Saisir un point ou un lien manuellement</summary>
                                <div class="mt-3 space-y-3">
                                    <label class="block min-w-0 text-sm font-medium">Coordonnées du point (facultatif)
                                        <input data-point-input type="text" autocomplete="off" placeholder="36.7525, 3.04197" value="{{ $addressPoint }}" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                                    </label>
                                    <p class="text-xs text-[#45464e] dark:text-neutral-300">Deux valeurs décimales séparées par une virgule. Choisir un point génère automatiquement son lien de carte.</p>
                                    <input type="hidden" name="latitude" value="{{ $addressLatitude }}">
                                    <input type="hidden" name="longitude" value="{{ $addressLongitude }}">
                                    @error('latitude')<p class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
                                    @error('longitude')<p class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
                                    <p data-point-error role="alert" hidden class="text-sm text-red-700 dark:text-red-300"></p>
                                    <div class="flex flex-wrap gap-2">
                                        <button type="button" data-point-apply class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]">Valider le point</button>
                                        <button type="button" data-point-clear class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]">Retirer le point</button>
                                    </div>
                                    <label class="block min-w-0 text-sm font-medium">Lien Google Maps ou OpenStreetMap (facultatif)
                                        <input type="url" name="map_url" maxlength="255" placeholder="https://..." value="{{ old('map_url', $editing?->payload['map_url'] ?? '') }}" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                                        @error('map_url')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                                    </label>
                                    <p class="text-xs text-[#45464e] dark:text-neutral-300">Un lien Google Maps s’ouvre directement dans Google Maps. Un lien court ne permet pas de placer automatiquement le repère.</p>
                                </div>
                            </details>
                        </div>
                    </section>
                    <section aria-labelledby="address-hours-heading" class="min-w-0 space-y-4 border-t border-[#c6c6ce] pt-6 dark:border-[#303030]">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="flex min-w-0 items-start gap-3">
                                <div class="flex size-9 shrink-0 items-center justify-center rounded-md bg-[#e7eff1] dark:bg-[#171717]"><flux:icon.clock class="size-5" /></div>
                                <div><h3 id="address-hours-heading" class="text-base font-semibold">Horaires d’ouverture</h3><p class="text-sm text-[#45464e] dark:text-neutral-300">Choisissez un raccourci ou renseignez chaque jour.</p></div>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <button type="button" data-hours-reset class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]">Réinitialiser les horaires</button>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-2" aria-label="Raccourcis horaires">
                            <button type="button" data-hours-weekdays hidden class="inline-flex min-h-9 items-center rounded-md border border-[#c6c6ce] px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] dark:border-[#303030] dark:hover:bg-[#171717]"></button>
                            <details class="rounded-md border border-[#c6c6ce] p-3 dark:border-[#303030]">
                                <summary class="cursor-pointer text-sm font-medium">Tous les jours</summary>
                                <div class="mt-3 flex flex-wrap items-end gap-3">
                                    <label class="text-sm">Ouverture <input type="time" data-hours-common-open class="block rounded-md border border-[#c6c6ce] bg-white px-2 py-1 dark:border-[#303030] dark:bg-black"></label>
                                    <label class="text-sm">Fermeture <input type="time" data-hours-common-close class="block rounded-md border border-[#c6c6ce] bg-white px-2 py-1 dark:border-[#303030] dark:bg-black"></label>
                                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" data-hours-common-next> Ferme le lendemain</label>
                                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" data-hours-common-all checked> Appliquer à tous les jours</label>
                                    <button type="button" data-hours-common-apply class="rounded-md border border-[#c6c6ce] px-3 py-2 text-sm dark:border-[#303030]">Appliquer</button>
                                </div>
                            </details>
                        </div>
                        <textarea hidden name="opening_hours">{{ $addressHoursJson }}</textarea>
                        @error('opening_hours')<p class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</p>@enderror
                        <p data-hours-error hidden role="alert" class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-800 dark:border-red-900 dark:bg-red-950 dark:text-red-200"></p>
                        <div class="divide-y divide-[#c6c6ce] overflow-hidden rounded-lg border border-[#c6c6ce] dark:divide-[#303030] dark:border-[#303030]">
                            @foreach ($addressDays as $dayKey => $dayLabel)
                                <div data-day="{{ $dayKey }}" data-day-name="{{ $dayLabel }}" class="min-w-0 p-3 sm:p-4">
                                    <div class="flex flex-wrap items-center justify-between gap-3">
                                        <label for="address-day-{{ $dayKey }}" class="text-sm font-semibold">{{ $dayLabel }}</label>
                                        <select id="address-day-{{ $dayKey }}" data-day-state class="block w-auto max-w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                                            <option value="unknown">Non renseigné</option>
                                            <option value="open">Ouvert</option>
                                            <option value="closed">Fermé</option>
                                        </select>
                                    </div>
                                    <div data-day-slots hidden class="mt-3 space-y-3">
                                        <button data-add-slot type="button" disabled class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]">+ Ajouter une plage</button>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        <template data-slot-template>
                            <div data-slot class="min-w-0 rounded-md bg-[#f2fbfd] p-3 dark:bg-[#171717]">
                                <div class="grid min-w-0 grid-cols-2 gap-3">
                                    <label class="block min-w-0 text-sm font-medium">Ouverture<input type="time" step="60" data-opens class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white"></label>
                                    <label class="block min-w-0 text-sm font-medium">Fermeture<input type="time" step="60" data-closes class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white"></label>
                                </div>
                                <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                                    <label class="flex items-center gap-2 text-xs"><input type="checkbox" data-next class="size-4 accent-black dark:accent-white"> Ferme le lendemain</label>
                                    <button type="button" data-remove-slot class="text-xs font-medium text-red-700 underline dark:text-red-300">Retirer cette plage</button>
                                </div>
                            </div>
                        </template>
                        <p class="text-xs leading-5 text-[#45464e] dark:text-neutral-300">« Non renseigné » ne signifie pas « fermé ». Ajoutez plusieurs plages pour les pauses ; cochez « Ferme le lendemain » pour les horaires nocturnes. Les heures ne doivent pas se chevaucher.</p>
                    </section>
                    <section aria-labelledby="address-visibility-heading" class="min-w-0 space-y-4 border-t border-[#c6c6ce] pt-6 dark:border-[#303030]">
                        <h3 id="address-visibility-heading" class="text-base font-semibold">Affichage sur la boutique</h3>
                        <div class="divide-y divide-[#c6c6ce] rounded-lg border border-[#c6c6ce] dark:divide-[#303030] dark:border-[#303030]">
                            <label class="flex cursor-pointer items-center justify-between gap-4 p-4">
                                <span class="min-w-0"><span class="block text-sm font-semibold">Adresse visible</span><span class="mt-1 block text-xs text-[#45464e] dark:text-neutral-300">Autoriser l’affichage public du lieu et de ses coordonnées.</span>@error('visible')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror</span>
                                <input type="hidden" name="visible" value="0"><input type="checkbox" name="visible" value="1" @checked(old('visible', $editing?->visible ?? true)) class="size-5 shrink-0 accent-black dark:accent-white">
                            </label>
                            <label class="flex cursor-pointer items-center justify-between gap-4 p-4">
                                <span class="min-w-0"><span class="block text-sm font-semibold">Adresse principale</span><span class="mt-1 block text-xs text-[#45464e] dark:text-neutral-300">Définir ce lieu comme adresse principale de la boutique.</span>@error('is_primary')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror</span>
                                <input type="hidden" name="is_primary" value="0"><input type="checkbox" name="is_primary" value="1" @checked(old('is_primary', $editing?->is_primary ?? false)) class="size-5 shrink-0 accent-black dark:accent-white">
                            </label>
                        </div>
                        <input type="hidden" name="position" value="{{ $editing?->position ?? 0 }}">
                        <details class="rounded-md border border-[#c6c6ce] p-3 dark:border-[#303030]">
                            <summary class="cursor-pointer text-sm font-medium">Options avancées</summary>
                            <p class="mt-3 text-sm font-medium">Ordre d’affichage</p>
                            <p class="mt-2 text-xs text-[#45464e] dark:text-neutral-300">Glissez les adresses enregistrées pour les classer, puis enregistrez leur ordre.</p>
                            <a href="#ordre-adresses" class="mt-2 inline-block text-sm underline">Classer les adresses</a>
                        </details>
                    </section>
                    <div class="flex flex-wrap items-center justify-end gap-3 border-t border-[#c6c6ce] pt-4 dark:border-[#303030]">
                        @if ($editing)<a class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50 dark:border-[#303030] dark:bg-black dark:hover:bg-[#171717]" href="{{ route('tenant.admin.shop.addresses.index', absolute: false) }}">Annuler</a>@endif
                        <button type="submit" data-address-submit disabled class="inline-flex min-h-10 items-center justify-center rounded-md bg-black px-5 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-[#262626] disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2 dark:bg-white dark:text-black dark:hover:bg-neutral-200">{{ $editing ? 'Enregistrer les modifications' : 'Créer l’adresse' }}</button>
                    </div>
                </form>
            </section>
        @endif
    </div>
    <script>
(() => {
    'use strict';
    const initializedForms = new WeakSet();
    const dayKeys = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
    const validTime = value => typeof value === 'string' && /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(value);
    const minutes = value => Number(value.slice(0, 2)) * 60 + Number(value.slice(3));
    const parsePoint = value => {
        const match = String(value).trim().match(/^(-?\d{1,3}(?:\.\d{1,7})?)\s*[,;]\s*(-?\d{1,3}(?:\.\d{1,7})?)$/);
        if (!match) return null;
        const lat = Number(match[1]), lon = Number(match[2]);
        return Math.abs(lat) <= 90 && Math.abs(lon) <= 180 ? {lat, lon} : null;
    };
    const coordinate = value => {
        const fixed = value.toFixed(7).replace(/\.?(?:0+)$/, '');
        return fixed === '-0' ? '0' : fixed;
    };
    const pointText = point => `${coordinate(point.lat)}, ${coordinate(point.lon)}`;
    const mapLink = point => `https://www.openstreetmap.org/?mlat=${coordinate(point.lat)}&mlon=${coordinate(point.lon)}#map=18/${coordinate(point.lat)}/${coordinate(point.lon)}`;

    function initialize() {
        const form = document.querySelector('[data-aydra-address-form]');
        if (!form || initializedForms.has(form)) return;
        initializedForms.add(form);
        const find = selector => form.querySelector(selector);
        const submit = find('[data-address-submit]');
        const generalError = find('[data-address-client-error]');
        const hoursError = find('[data-hours-error]');
        const hoursInput = find('[name="opening_hours"]');
        const dayRows = Array.from(form.querySelectorAll('[data-day]'));
        const slotTemplate = find('[data-slot-template]');
        const province = find('[name="province_uuid"]');
        const municipality = find('[name="municipality_uuid"]');
        const address = find('[name="address"]');
        const suggestions = find('[data-address-suggestions]');
        const searchStatus = find('[data-address-search-status]');
        const originalAddress = address.value.trim();
        const editingAddress = @js($editing !== null);
        let selectedAddress = editingAddress ? originalAddress : '';
        let searchTimer = null;
        let searchController = null;
        const groups = Array.from(find('[data-municipalities-template]').content.querySelectorAll('optgroup'));
        const lat = find('[name="latitude"]');
        const lon = find('[name="longitude"]');
        const mapUrl = find('[name="map_url"]');
        const pointInput = find('[data-point-input]');
        const pointStatus = find('[data-point-status]');
        const pointError = find('[data-point-error]');
        const mapPane = find('[data-map-pane]');
        const mapView = find('[data-map-view]');
        const tileLayer = find('[data-map-tiles]');
        const marker = find('[data-map-marker]');
        const mapStatus = find('[data-map-status]');
        const loadMap = find('[data-map-load]');
        const show = (element, message) => { element.textContent = message; element.hidden = !message; };
        let invalidSchedule = false;
        let savedPointText = pointInput.value.trim();
        let point = parsePoint(savedPointText);
        try {
            const host = new URL(mapUrl.value).hostname.toLowerCase();
            if (['share.google', 'maps.app.goo.gl', 'goo.gl', 'google.com', 'www.google.com', 'maps.google.com'].includes(host)) point = null;
        } catch { /* An empty or invalid link cannot identify a Google location. */ }
        let mapActive = false;
        let center = point ? {...point} : {lat: 28.0, lon: 2.5}; // Country overview, not a selected address.
        let zoom = point ? 16 : 5;
        let pointer = null;
        let resizeObserver = null;
        let submitting = false;
        submit.disabled = true;
        mapPane.hidden = true;
        tileLayer.replaceChildren();
        marker.hidden = true;
        loadMap.textContent = 'Afficher la carte';
        loadMap.setAttribute('aria-expanded', 'false');

        function filterMunicipalities(preserve) {
            const previous = preserve ? (municipality.value || municipality.dataset.current || '') : '';
            const placeholder = new Option(province.value ? 'Choisir une commune' : 'Sélectionner d’abord une wilaya', '');
            municipality.replaceChildren(placeholder);
            const group = groups.find(g => g.dataset.province === province.value);
            if (group) municipality.append(...Array.from(group.children).map(option => option.cloneNode(true)));
            municipality.value = Array.from(municipality.options).some(option => option.value === previous) ? previous : '';
            municipality.disabled = !group;
        }
        province.addEventListener('change', () => filterMunicipalities(false));
        filterMunicipalities(true);

        function updateDay(row) {
            const open = row.querySelector('[data-day-state]').value === 'open';
            const slots = row.querySelector('[data-day-slots]');
            slots.hidden = !open;
            for (const control of slots.querySelectorAll('input, button')) control.disabled = !open;
            row.querySelector('[data-add-slot]').disabled = !open || slots.querySelectorAll('[data-slot]').length >= 12;
        }
        function addSlot(row, initial = {}) {
            const slots = row.querySelector('[data-day-slots]');
            if (slots.querySelectorAll('[data-slot]').length >= 12) return;
            const fragment = slotTemplate.content.cloneNode(true);
            const slot = fragment.querySelector('[data-slot]');
            slot.querySelector('[data-opens]').value = initial.opens_at || '';
            slot.querySelector('[data-closes]').value = initial.closes_at || '';
            slot.querySelector('[data-next]').checked = initial.closes_next_day === true;
            slot.querySelector('[data-remove-slot]').addEventListener('click', () => {
                slot.remove();
                if (!slots.querySelector('[data-slot]')) row.querySelector('[data-day-state]').value = 'closed';
                updateDay(row);
                updateWeekdays();
            });
            slots.insertBefore(fragment, row.querySelector('[data-add-slot]'));
            updateDay(row);
        }
        function setDay(row, state, slots = []) {
            for (const slot of row.querySelectorAll('[data-slot]')) slot.remove();
            row.querySelector('[data-day-state]').value = state;
            if (state === 'open') for (const slot of slots.length ? slots : [{}]) addSlot(row, slot);
            updateDay(row);
        }
        for (const row of dayRows) {
            row.querySelector('[data-day-state]').addEventListener('change', () => {
                if (row.querySelector('[data-day-state]').value === 'open' && !row.querySelector('[data-slot]')) addSlot(row);
                updateDay(row);
            });
            row.querySelector('[data-add-slot]').addEventListener('click', () => addSlot(row));
        }
        function loadSchedule() {
            try {
                let schedule = hoursInput.value.trim() ? JSON.parse(hoursInput.value) : null;
                if (Array.isArray(schedule) && schedule.length === 0) schedule = null;
                if (schedule !== null && (typeof schedule !== 'object' || Array.isArray(schedule) || Object.keys(schedule).some(k => !dayKeys.includes(k)))) throw new Error();
                for (const key of Object.keys(schedule || {})) {
                    const slots = schedule[key];
                    if (!Array.isArray(slots) || slots.length > 12 || slots.some(s => !s || typeof s !== 'object' || Object.keys(s).length !== 3 || !validTime(s.opens_at) || !validTime(s.closes_at) || typeof s.closes_next_day !== 'boolean')) throw new Error();
                }
                for (const row of dayRows) {
                    const slots = schedule?.[row.dataset.day];
                    setDay(row, slots === undefined ? 'unknown' : slots.length ? 'open' : 'closed', slots || []);
                }
            } catch {
                invalidSchedule = true;
                show(hoursError, 'Les horaires précédents ne peuvent pas être relus. Corrigez-les en utilisant « Réinitialiser les horaires » avant d’enregistrer.');
            }
        }
        loadSchedule();
        const weekdays = find('[data-hours-weekdays]');
        function updateWeekdays() {
            const monday = dayRows[0];
            const slots = Array.from(monday.querySelectorAll('[data-slot]')).map(readSlot);
            const valid = monday.querySelector('[data-day-state]').value === 'open' && slots.length > 0
                && slots.every(slot => validTime(slot.opens_at) && validTime(slot.closes_at)
                    && minutes(slot.closes_at) + (slot.closes_next_day ? 1440 : 0) > minutes(slot.opens_at));
            weekdays.hidden = !valid;
            if (valid) weekdays.textContent = `Lun–ven · ${slots.map(slot => `${slot.opens_at}–${slot.closes_at}${slot.closes_next_day ? ' (lendemain)' : ''}`).join(', ')}`;
        }
        form.addEventListener('input', updateWeekdays);
        form.addEventListener('change', updateWeekdays);
        updateWeekdays();
        weekdays.addEventListener('click', () => {
            if (invalidSchedule) { show(hoursError, 'Réinitialisez d’abord les horaires illisibles.'); return; }
            const slots = Array.from(dayRows[0].querySelectorAll('[data-slot]')).map(readSlot);
            if (!window.confirm('Appliquer les horaires du lundi du mardi au vendredi ?')) return;
            for (const row of dayRows.slice(1, 5)) setDay(row, 'open', slots);
            show(hoursError, '');
        });
        find('[data-hours-common-apply]').addEventListener('click', () => {
            if (invalidSchedule) { show(hoursError, 'Réinitialisez d’abord les horaires illisibles.'); return; }
            const slot = {opens_at: find('[data-hours-common-open]').value, closes_at: find('[data-hours-common-close]').value,
                closes_next_day: find('[data-hours-common-next]').checked};
            if (!validTime(slot.opens_at) || !validTime(slot.closes_at)
                || minutes(slot.closes_at) + (slot.closes_next_day ? 1440 : 0) <= minutes(slot.opens_at)) {
                show(hoursError, 'Vérifiez les heures et l’option « lendemain ».'); return;
            }
            const rows = find('[data-hours-common-all]').checked ? dayRows : dayRows.slice(0, 1);
            if (!window.confirm('Remplacer les horaires des jours concernés ?')) return;
            for (const row of rows) setDay(row, 'open', [slot]);
            updateWeekdays();
            show(hoursError, '');
        });
        find('[data-hours-reset]').addEventListener('click', () => {
            if (!window.confirm('Effacer les horaires dans ce formulaire ? Les données enregistrées ne changeront qu’après validation.')) return;
            for (const row of dayRows) setDay(row, 'unknown');
            invalidSchedule = false;
            updateWeekdays();
            show(hoursError, '');
        });
        function readSlot(slot) {
            return {opens_at: slot.querySelector('[data-opens]').value, closes_at: slot.querySelector('[data-closes]').value, closes_next_day: slot.querySelector('[data-next]').checked};
        }
        function serializeSchedule() {
            if (invalidSchedule) throw new Error('Réinitialisez les horaires illisibles avant d’enregistrer.');
            const schedule = {}, intervals = [];
            for (const row of dayRows) {
                const state = row.querySelector('[data-day-state]').value;
                const name = row.dataset.dayName;
                if (state === 'unknown') continue;
                const slots = state === 'closed' ? [] : Array.from(row.querySelectorAll('[data-slot]')).map(readSlot);
                if (state === 'open' && !slots.length) throw new Error(`${name} : ajoutez une plage horaire.`);
                for (const slot of slots) {
                    if (!validTime(slot.opens_at) || !validTime(slot.closes_at)) throw new Error(`${name} : renseignez les deux heures.`);
                    const start = minutes(slot.opens_at), end = minutes(slot.closes_at) + (slot.closes_next_day ? 1440 : 0);
                    if (end <= start || end - start > 1440) throw new Error(`${name} : vérifiez la fermeture et l’option « lendemain ».`);
                    const dayOffset = dayKeys.indexOf(row.dataset.day) * 1440;
                    intervals.push([dayOffset + start, dayOffset + end, name]);
                }
                schedule[row.dataset.day] = slots;
            }
            for (let i = 0; i < intervals.length; i++) for (let j = i + 1; j < intervals.length; j++) {
                const [a, b, name] = intervals[i], [c, d, other] = intervals[j];
                if ([-10080, 0, 10080].some(offset => a < d + offset && c + offset < b)) throw new Error(`Les plages de ${name.toLowerCase()} et ${other.toLowerCase()} se chevauchent.`);
            }
            return Object.keys(schedule).length ? JSON.stringify(schedule) : '';
        }

        function project(location, level) {
            const size = 256 * 2 ** level;
            const angle = Math.max(-85.05112878, Math.min(85.05112878, location.lat)) * Math.PI / 180;
            return {x: (location.lon + 180) / 360 * size, y: (1 - Math.asinh(Math.tan(angle)) / Math.PI) / 2 * size};
        }
        function unproject(x, y, level) {
            const size = 256 * 2 ** level;
            return {lat: Math.atan(Math.sinh(Math.PI * (1 - 2 * Math.max(0, Math.min(size, y)) / size))) * 180 / Math.PI, lon: ((x / size * 360) % 360 + 360) % 360 - 180};
        }
        // x is measured from -180 degrees. Normalize at the antimeridian.
        function fromPixels(x, y) {
            return unproject(x, y, zoom);
        }
        function origin() {
            const p = project(center, zoom);
            return {x: p.x - mapView.clientWidth / 2, y: p.y - mapView.clientHeight / 2};
        }
        function renderMap() {
            if (!mapActive || !mapView.clientWidth || !mapView.clientHeight || !form.isConnected) return;
            const o = origin(), w = mapView.clientWidth, h = mapView.clientHeight, count = 2 ** zoom;
            const existing = new Map(Array.from(tileLayer.children).map(img => [img.dataset.tile, img]));
            const needed = new Set();
            show(mapStatus, '');
            for (let x = Math.floor(o.x / 256); x <= Math.floor((o.x + w - 1) / 256); x++) {
                for (let y = Math.max(0, Math.floor(o.y / 256)); y <= Math.min(count - 1, Math.floor((o.y + h - 1) / 256)); y++) {
                    const key = `${zoom}/${x}/${y}`;
                    needed.add(key);
                    let img = existing.get(key);
                    if (!img) {
                        img = document.createElement('img');
                        img.dataset.tile = key;
                        img.alt = '';
                        img.draggable = false;
                        img.referrerPolicy = 'strict-origin-when-cross-origin';
                        img.style.cssText = 'position:absolute;width:256px;height:256px;max-width:none;pointer-events:none;user-select:none;';
                        img.addEventListener('error', () => show(mapStatus, 'Certaines tuiles sont indisponibles. Vous pouvez toujours saisir un point ou un lien manuellement.'));
                        img.src = `https://tile.openstreetmap.org/${zoom}/${((x % count) + count) % count}/${y}.png`;
                        tileLayer.append(img);
                    } else if (img.complete && img.naturalWidth === 0) {
                        show(mapStatus, 'Certaines tuiles sont indisponibles. La saisie manuelle reste disponible.');
                    }
                    img.style.left = `${x * 256 - o.x}px`;
                    img.style.top = `${y * 256 - o.y}px`;
                }
            }
            for (const [key, img] of existing) if (!needed.has(key)) img.remove();
            renderMarker();
            find('[data-zoom-label]').textContent = `Zoom ${zoom}`;
        }
        function renderMarker() {
            marker.hidden = true;
            if (!point || !mapActive || Math.abs(point.lat) > 85.05112878) return;
            const p = project(point, zoom), c = project(center, zoom), size = 256 * 2 ** zoom;
            const dx = ((p.x - c.x + size / 2) % size + size) % size - size / 2;
            const left = mapView.clientWidth / 2 + dx;
            const top = mapView.clientHeight / 2 + p.y - c.y;
            if (left < 0 || left > mapView.clientWidth || top < 0 || top > mapView.clientHeight) return;
            marker.style.left = `${left}px`;
            marker.style.top = `${top}px`;
            marker.hidden = false;
        }
        function updatePointStatus() {
            show(pointStatus, point ? `Point sélectionné : ${pointText(point)}` : mapUrl.value.trim() ? 'Lien enregistré : ouvrez-le pour voir le lieu exact.' : 'Aucun point GPS sélectionné.');
        }
        function setPoint(value, recenter = false) {
            point = {lat: Number(coordinate(value.lat)), lon: Number(coordinate(value.lon))};
            lat.value = coordinate(point.lat);
            lon.value = coordinate(point.lon);
            savedPointText = pointText(point);
            pointInput.value = savedPointText;
            mapUrl.value = mapLink(point);
            show(pointError, '');
            updatePointStatus();
            if (recenter) { center = {...point}; zoom = Math.max(zoom, 16); renderMap(); }
            else renderMarker();
        }
        function clearPoint() {
            if (point && mapUrl.value === mapLink(point)) mapUrl.value = '';
            point = null;
            lat.value = lon.value = pointInput.value = savedPointText = '';
            show(pointError, '');
            updatePointStatus(); renderMarker();
        }
        function acceptManualPoint() {
            const raw = pointInput.value.trim();
            if (!raw) { clearPoint(); return true; }
            const parsed = parsePoint(raw);
            if (!parsed) { show(pointError, 'Saisissez deux coordonnées décimales séparées par une virgule, avec 7 décimales au maximum.'); return false; }
            setPoint(parsed, true); return true;
        }
        address.addEventListener('input', () => {
            const query = address.value.trim();
            selectedAddress = editingAddress && query === originalAddress ? originalAddress : '';
            suggestions.replaceChildren();
            clearTimeout(searchTimer);
            if (searchController) searchController.abort();
            if (query.length < 3 || selectedAddress) {
                searchStatus.textContent = 'Saisissez au moins trois caractères pour rechercher une adresse.';
                return;
            }
            searchStatus.textContent = 'Recherche en cours…';
            searchTimer = setTimeout(async () => {
                const controller = new AbortController();
                searchController = controller;
                const timeout = setTimeout(() => controller.abort(), 8000);
                try {
                    const url = new URL('https://photon.komoot.io/api/');
                    url.search = new URLSearchParams({q: query, limit: '5', lang: 'fr'}).toString();
                    const response = await fetch(url, {signal: controller.signal});
                    if (!response.ok) throw new Error('Address search failed');
                    const data = await response.json();
                    if (address.value.trim() !== query || !Array.isArray(data.features)) return;
                    for (const feature of data.features) {
                        const [longitude, latitude] = feature?.geometry?.coordinates ?? [];
                        if (!Number.isFinite(latitude) || !Number.isFinite(longitude) || Math.abs(latitude) > 90 || Math.abs(longitude) > 180) continue;
                        const p = feature.properties ?? {};
                        const label = [...new Set([p.name, [p.housenumber, p.street].filter(Boolean).join(' '), p.city, p.state, p.country].filter(value => typeof value === 'string' && value.trim()))].join(', ');
                        if (!label) continue;
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'block w-full rounded-md border border-[#c6c6ce] px-3 py-2 text-left text-sm dark:border-[#303030]';
                        button.textContent = label;
                        button.addEventListener('click', () => {
                            address.value = label;
                            selectedAddress = label;
                            suggestions.replaceChildren();
                            setPoint({lat: latitude, lon: longitude}, true);
                            if (!mapActive) loadMap.click();
                            searchStatus.textContent = 'Adresse sélectionnée. Vérifiez son emplacement sur la carte.';
                        });
                        suggestions.append(button);
                    }
                    searchStatus.textContent = suggestions.children.length ? 'Choisissez votre adresse dans la liste.' : 'Aucune adresse trouvée. Précisez votre recherche.';
                } catch (error) {
                    if (address.value.trim() === query) searchStatus.textContent = 'Recherche indisponible. Vérifiez votre connexion et réessayez.';
                } finally {
                    clearTimeout(timeout);
                    if (searchController === controller) searchController = null;
                }
            }, 1000);
        });
        updatePointStatus();
        mapUrl.addEventListener('input', () => {
            if ((lat.value || lon.value) && (!point || mapUrl.value.trim() !== mapLink(point))) {
                clearPoint();
                center = {lat: 28.0, lon: 2.5};
                zoom = 5;
                renderMap();
            }
            updatePointStatus();
        });
        find('[data-point-apply]').addEventListener('click', acceptManualPoint);
        find('[data-point-clear]').addEventListener('click', () => { clearPoint(); });
        loadMap.addEventListener('click', () => {
            mapActive = !mapActive;
            mapPane.hidden = !mapActive;
            loadMap.textContent = mapActive ? 'Masquer la carte' : 'Afficher la carte';
            loadMap.setAttribute('aria-expanded', String(mapActive));
            if (mapActive) { renderMap(); if (typeof ResizeObserver !== 'undefined' && !resizeObserver) { resizeObserver = new ResizeObserver(renderMap); resizeObserver.observe(mapView); } }
            else { tileLayer.replaceChildren(); if (resizeObserver) { resizeObserver.disconnect(); resizeObserver = null; } }
        });
        function pan(dx, dy) { const p = project(center, zoom); center = fromPixels(p.x + dx, p.y + dy); renderMap(); }
        function changeZoom(delta) { zoom = Math.min(19, Math.max(3, zoom + delta)); renderMap(); }
        find('[data-map-plus]').addEventListener('click', () => changeZoom(1));
        find('[data-map-minus]').addEventListener('click', () => changeZoom(-1));
        find('[data-map-center]').addEventListener('click', () => setPoint(center));
        for (const button of form.querySelectorAll('[data-pan]')) button.addEventListener('click', () => { const [dx, dy] = button.dataset.pan.split(',').map(Number); pan(dx, dy); });
        mapView.addEventListener('keydown', event => {
            const deltas = {ArrowLeft: [-100,0], ArrowRight: [100,0], ArrowUp: [0,-100], ArrowDown: [0,100]};
            if (deltas[event.key]) { event.preventDefault(); pan(...deltas[event.key]); }
            else if (event.key === '+' || event.key === '-') { event.preventDefault(); changeZoom(event.key === '+' ? 1 : -1); }
            else if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); setPoint(center); }
        });
        mapView.addEventListener('pointerdown', event => {
            if (event.button !== 0 || !event.isPrimary) return;
            pointer = {id: event.pointerId, x: event.clientX, y: event.clientY};
            mapView.setPointerCapture(event.pointerId);
        });
        mapView.addEventListener('pointercancel', () => { pointer = null; });
        mapView.addEventListener('pointerup', event => {
            if (!pointer || pointer.id !== event.pointerId) return;
            const dx = event.clientX - pointer.x, dy = event.clientY - pointer.y;
            pointer = null;
            if (Math.hypot(dx, dy) > 8) { pan(-dx, -dy); return; }
            const rect = mapView.getBoundingClientRect(), o = origin();
            setPoint(fromPixels(o.x + event.clientX - rect.left, o.y + event.clientY - rect.top));
        });
        form.addEventListener('invalid', event => {
            if (event.target instanceof HTMLElement) {
                const details = event.target.closest('details');
                if (details) details.open = true;
            }
        }, true);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (submitting) { event.preventDefault(); return; }
            show(generalError, '');
            show(hoursError, '');
            if (!selectedAddress || address.value.trim() !== selectedAddress) {
                event.preventDefault(); show(generalError, 'Choisissez une adresse dans les suggestions.'); address.focus(); return;
            }
            try { hoursInput.value = serializeSchedule(); }
            catch (error) { event.preventDefault(); show(hoursError, error.message); hoursError.scrollIntoView({block: 'center'}); return; }
            if (pointInput.value.trim() !== savedPointText && !acceptManualPoint()) { event.preventDefault(); find('[data-location-details]').open = true; pointInput.focus(); return; }
            if ((lat.value || lon.value) && !parsePoint(`${lat.value}, ${lon.value}`)) {
                event.preventDefault(); find('[data-location-details]').open = true; show(pointError, 'Vérifiez le point GPS enregistré ou retirez-le explicitement.'); pointInput.focus(); return;
            }
            if (!province.value || !municipality.value) { event.preventDefault(); show(generalError, 'Sélectionnez une wilaya et une commune.'); province.focus(); return; }
            submitting = true;
            submit.disabled = true;
            try {
                const response = await fetch(form.action, {
                    method: 'POST', body: new FormData(form), credentials: 'same-origin',
                    headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                });
                if (response.status === 422) {
                    const result = await response.json();
                    const messages = Object.values(result.errors || {}).flat().filter(message => typeof message === 'string');
                    show(generalError, messages.join(' ') || 'Vérifiez les informations saisies.');
                    generalError.scrollIntoView({block: 'center'});
                    return;
                }
                if (!response.ok || !response.redirected) {
                    show(generalError, 'Impossible d’enregistrer l’adresse. Réessayez.');
                    return;
                }
                window.location.assign(response.url);
            } catch {
                show(generalError, 'Connexion indisponible. Réessayez.');
            } finally {
                submitting = false;
                submit.disabled = false;
            }
        });
        window.addEventListener('pageshow', event => { if (event.persisted && form.isConnected) { submitting = false; submit.disabled = false; } });
        submit.disabled = false;
    }
    // Ordinary requests and Livewire navigation both initialize a fresh form.
    if (!window.aydraAddressFormInit) {
        window.aydraAddressFormInit = () => {
            try { initialize(); } catch (error) {
                const box = document.querySelector('[data-aydra-address-form] [data-address-client-error]');
                if (box) { box.textContent = 'Impossible de préparer le formulaire. Rechargez la page avant toute modification.'; box.hidden = false; }
                console.error('Aydra address form initialization failed.', error);
            }
        };
        document.addEventListener('livewire:navigated', window.aydraAddressFormInit);
    }
    window.aydraAddressFormInit();
})();
    </script>
</x-tenant::layouts.app>

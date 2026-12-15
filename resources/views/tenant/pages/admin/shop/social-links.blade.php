<x-tenant::layouts.app :title="__('Réseaux sociaux')" :shop-name="$shop->shop_name" :user-name="$userName">
    @php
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
        $networkOptions = ['Facebook', 'Instagram', 'TikTok', 'YouTube', 'WhatsApp', 'X', 'LinkedIn', 'Telegram', 'Snapchat', 'Pinterest', 'Messenger', 'Discord', 'Threads', 'Autre'];
        $selectedNetwork = old('network', $editing?->payload['network'] ?? '');
        $selectedNetwork = is_string($selectedNetwork) ? $selectedNetwork : '';
        if ($selectedNetwork !== '' && ! in_array($selectedNetwork, $networkOptions, true)) {
            $networkOptions[] = $selectedNetwork;
        }
    @endphp
    <div class="mx-auto w-full max-w-6xl min-w-0 space-y-6 text-black dark:text-white">
        <header class="min-w-0 rounded-[10px] border border-[#c6c6ce] bg-white dark:border-[#303030] dark:bg-[#101010]">
            <div class="flex flex-wrap items-start justify-between gap-4 p-5 sm:p-6">
                <div class="min-w-0 space-y-1">
                    <h1 class="text-2xl font-bold tracking-tight">Liens sociaux publics</h1>
                    <p class="text-sm leading-5 text-[#45464e] dark:text-neutral-300">Gérez les liens publics vers vos réseaux sociaux et leur visibilité.</p>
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
                        <a href="{{ route('tenant.admin.shop.addresses.index', absolute: false) }}" class="rounded border border-transparent px-4 py-2 text-sm font-medium text-[#45464e] transition-colors hover:bg-white/70 hover:text-black dark:text-neutral-300 dark:hover:bg-[#262626] dark:hover:text-white">Adresses et horaires</a>
                    @endcan
                    @can('viewAny', [\App\Models\Tenant\Shop\ShopSocialLink::class, $shop])
                        <a href="{{ route('tenant.admin.shop.social-links.index', absolute: false) }}" aria-current="page" class="rounded border border-[#c6c6ce] bg-white px-4 py-2 text-sm font-semibold text-black shadow-sm dark:border-[#303030] dark:bg-black dark:text-white">Réseaux sociaux</a>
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
                    <h2 id="shop-items-title" class="text-base font-semibold">Liens sociaux enregistrés</h2>
                    <p class="mt-1 text-sm leading-5 text-[#45464e] dark:text-neutral-300">Retrouvez les réseaux associés à la boutique ou à un lieu.</p>
                </div>
                <span class="rounded-full border border-[#c6c6ce] dark:border-[#303030] px-3 py-1 text-xs font-medium">{{ $items->count() }}</span>
            </header>
            @php
                $canReorder = $items->count() > 1 && $items->every(fn ($item) => auth('tenant')->user()->can('update', $item));
            @endphp
            @if ($canReorder)
                <form id="social-order" method="POST" action="{{ route('tenant.admin.shop.social-links.reorder', absolute: false) }}" class="px-5 pt-4">
                    @csrf
                    <p class="mb-2 text-sm">Glissez les liens ou utilisez les flèches pour les classer.</p>
                    <button type="submit" class="rounded-md border px-3 py-2 text-sm">Enregistrer l’ordre</button>
                </form>
            @endif
            <div class="space-y-3 p-5 sm:p-6" x-data="{ dragged: null }">
                @forelse ($items as $item)
                    <div @if ($canReorder) draggable="true" x-on:dragstart="dragged = $el" x-on:dragover.prevent x-on:drop.prevent="if (dragged && dragged !== $el) $el.parentNode.insertBefore(dragged, $el); dragged = null" @endif class="flex min-w-0 flex-wrap items-center justify-between gap-4 rounded-md border border-[#c6c6ce] dark:border-[#303030] p-4 {{ $editing?->uuid === $item->uuid ? 'bg-[#e7eff1] dark:bg-[#171717]' : 'bg-white dark:bg-black' }}">
                        @if ($canReorder)
                            <input type="hidden" form="social-order" name="items[{{ $item->uuid }}]" value="{{ $tokens[$item->uuid] }}">
                            <div class="flex gap-1"><button type="button" aria-label="Monter ce lien" x-on:click="if ($el.closest('[draggable]').previousElementSibling) $el.closest('[draggable]').parentNode.insertBefore($el.closest('[draggable]'), $el.closest('[draggable]').previousElementSibling)">↑</button><button type="button" aria-label="Descendre ce lien" x-on:click="if ($el.closest('[draggable]').nextElementSibling) $el.closest('[draggable]').parentNode.insertBefore($el.closest('[draggable]').nextElementSibling, $el.closest('[draggable]'))">↓</button></div>
                        @endif
                        <div class="flex min-w-0 flex-1 items-start gap-3">
                            <div class="flex size-10 shrink-0 items-center justify-center rounded-md bg-[#e7eff1] dark:bg-[#171717]"><svg aria-hidden="true" class="size-5 shrink-0" viewBox="0 0 24 24" fill="currentColor" fill-rule="evenodd" ><path d="{{ $socialIcons[strtolower(trim((string) ($item->payload['network'] ?? '')))] ?? $socialIcons['other'] }}" /></svg></div>
                            <div class="min-w-0 space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <strong class="break-words text-sm font-semibold">{{ $item->payload['network'] ?? '' }}</strong>
                                    <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $item->visible ? 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-200' : 'bg-[#e7eff1] text-[#45464e] dark:bg-[#262626] dark:text-neutral-300' }}">{{ $item->visible ? 'Visible' : 'Masqué' }}</span>
                                </div>
                                @php($associatedPlace = $addresses->firstWhere('id', $item->shop_address_id))
                                @if ($associatedPlace)<p class="break-words text-xs text-[#45464e] dark:text-neutral-300">Lieu : {{ $associatedPlace->label }}</p>@endif
                                @if ($item->label)<p class="break-words text-sm">{{ $item->label }}</p>@endif
                                <p class="break-all text-sm text-[#45464e] dark:text-neutral-300">{{ $item->payload['url'] ?? '' }}</p>
                            </div>
                        </div>
                        <div class="flex shrink-0 flex-wrap items-center gap-2">
                            @can('update', $item)<a class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 dark:border-[#303030] dark:hover:bg-[#171717]" href="{{ route('tenant.admin.shop.social-links.edit', $item->uuid, false) }}">Modifier</a>@endcan
                            @can('archive', $item)
                                <form method="POST" action="{{ route('tenant.admin.shop.social-links.archive', $item->uuid, false) }}" onsubmit="return confirm('Archiver ce lien ?')">
                                    @csrf @method('DELETE')<input type="hidden" name="expected_state" value="{{ $tokens[$item->uuid] }}"><button type="submit" class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 dark:border-[#303030] dark:hover:bg-[#171717] text-red-700 dark:text-red-300">Archiver</button>
                                </form>
                            @endcan
                        </div>
                    </div>
                @empty <div class="rounded-md border border-dashed border-[#c6c6ce] dark:border-[#303030] px-4 py-8 text-center"><flux:icon.link class="mx-auto mb-3 size-7 text-[#45464e] dark:text-neutral-300" /><p class="text-sm leading-5 text-[#45464e] dark:text-neutral-300">Aucun lien social.</p></div> @endforelse
            </div>
        </section>
        @if ($editing ? auth('tenant')->user()->can('shop.social-links.update') : auth('tenant')->user()->can('shop.social-links.create'))
            <section id="shop-item-form" class="min-w-0 rounded-[10px] border border-[#c6c6ce] bg-white dark:border-[#303030] dark:bg-[#101010]">
                <header class="border-b border-[#c6c6ce] dark:border-[#303030] px-5 py-4 sm:px-6">
                    <h2 class="text-base font-semibold">{{ $editing ? 'Modifier le lien' : 'Ajouter un lien social' }}</h2>
                    <p class="mt-1 text-sm leading-5 text-[#45464e] dark:text-neutral-300">Les champs obligatoires doivent être renseignés avant l’enregistrement.</p>
                </header>
                <form method="POST" action="{{ $editing ? route('tenant.admin.shop.social-links.update', $editing->uuid, false) : route('tenant.admin.shop.social-links.store', absolute: false) }}" class="min-w-0 space-y-5 p-5 sm:p-6">
                    @csrf @if ($editing) @method('PUT') <input type="hidden" name="expected_state" value="{{ $tokens[$editing->uuid] }}"> @endif
                    <div class="grid min-w-0 grid-cols-1 gap-4 sm:grid-cols-2">
                    <label class="block min-w-0 text-sm font-medium">Réseau (Facebook, Instagram, TikTok, etc.) <div x-data="{ selected: @js($selectedNetwork), icons: @js($socialIcons) }" class="relative mt-2">
                            <span class="pointer-events-none absolute inset-y-0 left-3 flex items-center" aria-hidden="true">
                                <svg class="size-5" viewBox="0 0 24 24" fill="currentColor" fill-rule="evenodd"><path d="{{ $socialIcons[strtolower(trim($selectedNetwork))] ?? $socialIcons['other'] }}" x-bind:d="icons[selected.trim().toLowerCase()] || icons.other" /></svg>
                            </span>
                            <select name="network" required x-model="selected" class="block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white pl-10 pr-8 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                                <option value="">Choisir un réseau social</option>
                                @foreach ($networkOptions as $network)
                                    <option value="{{ $network }}" @selected($selectedNetwork === $network)>{{ $network }}</option>
                                @endforeach
                            </select>
                        </div>
                            @error('network')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                        </label>
                    <label class="block min-w-0 text-sm font-medium">URL publique <input name="url" required type="url" maxlength="255" value="{{ old('url', $editing?->payload['url'] ?? '') }}" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                            @error('url')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                        </label>
                    <label class="block min-w-0 text-sm font-medium">Position <input type="number" name="position" required min="0" value="{{ old('position', $editing?->position ?? 0) }}" class="mt-2 block w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2.5 text-sm text-black outline-none transition-colors focus:border-black focus:ring-1 focus:ring-black dark:border-[#303030] dark:bg-black dark:text-white dark:focus:border-white dark:focus:ring-white">
                            @error('position')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                        </label>
                    </div>
                    <label class="block min-w-0 text-sm font-medium"><input type="hidden" name="visible" value="0"><input class="mr-1 size-4 rounded border-[#c6c6ce] accent-black dark:accent-white" type="checkbox" name="visible" value="1" @checked(old('visible', $editing?->visible ?? true))> Visible
                            @error('visible')<span class="mt-1 block text-xs text-red-700 dark:text-red-300">{{ $message }}</span>@enderror
                        </label>
                    <div class="flex flex-wrap items-center justify-end gap-3 border-t border-[#c6c6ce] dark:border-[#303030] pt-4">
                    <button type="submit" class="inline-flex min-h-10 items-center justify-center rounded-md bg-black px-5 py-2.5 text-sm font-semibold text-white transition-colors hover:bg-[#262626] focus-visible:outline-2 focus-visible:outline-offset-2 dark:bg-white dark:text-black dark:hover:bg-neutral-200">{{ $editing ? 'Enregistrer' : 'Créer le lien' }}</button>
                    @if ($editing) <a class="inline-flex min-h-9 items-center justify-center rounded-md border border-[#c6c6ce] px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 dark:border-[#303030] dark:hover:bg-[#171717]" href="{{ route('tenant.admin.shop.social-links.index', absolute: false) }}">Annuler</a> @endif
                    </div>
                </form>
            </section>
        @endif
    </div>
</x-tenant::layouts.app>

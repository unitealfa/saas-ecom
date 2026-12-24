<x-tenant::layouts.app :title="$section" :shop-name="$shop->shop_name">
    <div class="mx-auto {{ $section === 'Vue de la boutique' ? 'max-w-none' : 'max-w-6xl min-w-0' }} space-y-6">
        @if ($draft === null)<flux:heading size="xl">{{ $section }}</flux:heading>@endif
        @if (session('status'))<flux:callout>{{ session('status') }}</flux:callout>@endif
        @if ($errors->any())<div role="alert" class="text-red-600">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        @if ($draft === null)
            <p>La configuration de la vitrine n’est pas encore initialisée.</p>
            @if (\App\Services\Tenant\Authorization\TenantAccess::canInitializeStorefront($actor))
                <form method="POST" action="{{ route('tenant.admin.storefront.initialize', absolute: false) }}">@csrf <flux:button type="submit">Initialiser</flux:button></form>
            @endif
        @else
        @if ($published === null)<div role="alert" class="rounded-md border border-amber-500 p-3">La version publiée est indisponible. Contactez l’administration avant de modifier la vitrine.</div>@endif
        @if ($section === 'Vue de la boutique')
            @include('tenant.pages.admin.storefront.editor')
        @endif
        @if ($section === 'Templates')
            @include('tenant.pages.admin.storefront.cart-templates')
            @php
                $canApplyTemplates = $published !== null && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.templates.update') && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.publish');
                $canPreviewTemplates = $published !== null && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.preview');
                $isCategory = $selection !== 'home';
                $family = $selection === 'home' ? 'home' : 'category';
                $categoryPage = $isCategory ? $published?->pages()->where('category_id', $selectedCategory?->id)->first() : null;
                $inherited = $isCategory && $categoryPage?->template === null;
                $selected = $selection === 'home' ? $published?->home_template : ($categoryPage?->template ?? $published?->category_template);
                $draftSelection = $selection === 'home' ? $draft->home_template : ($isCategory ? $selectedPage?->template : $draft->category_template);
                $publishedSelection = $isCategory ? $categoryPage?->template : $selected;
                $conflict = $published !== null && $draftSelection !== $publishedSelection;
                $models = $registry->forFamily($family);
                $rendered = $selected !== null ? $registry->forDisplay($family, $selected) : null;
                $activeCategories = $categories->filter(fn ($category) => $category->is_active);
                $categoriesById = $categories->keyBy('id');
                $exampleCategory = $isCategory ? $selectedCategory : null;
                $previewAvailable = $canPreviewTemplates && ($family === 'home' || $exampleCategory !== null);
            @endphp
            <div class="@container min-w-0 space-y-6 text-black dark:text-white">
                <header class="flex flex-wrap items-center justify-between gap-4 rounded-[10px] border border-[#c6c6ce] bg-white px-6 py-4 dark:border-[#303030] dark:bg-[#101010]">
                    <div class="min-w-0 space-y-1">
                        <h1 class="text-2xl font-bold tracking-tight">Templates</h1>
                        <p class="text-sm text-[#45464e] dark:text-neutral-300">Choisissez la mise en page de votre page d’accueil ou de vos catégories.</p>
                    </div>
                    <a href="{{ $isCategory && $selectedCategory ? route('tenant.storefront.category', $selectedCategory->slug, absolute: false) : route('tenant.home', absolute: false) }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-2 rounded-md border border-[#c6c6ce] px-4 py-2 text-sm font-medium hover:bg-[#e7eff1] dark:border-[#303030] dark:hover:bg-[#171717]">
                        Voir la version publiée <flux:icon.arrow-up-right class="size-4" />
                    </a>
                </header>
                <section aria-label="Cible du template" class="space-y-4 rounded-[10px] border border-[#c6c6ce] bg-white p-4 dark:border-[#303030] dark:bg-[#101010]">
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="text-xs font-medium text-[#45464e] dark:text-neutral-300">Cible :</span>
                        <nav aria-label="Pages de la boutique" class="flex min-w-0 max-w-full flex-wrap items-center gap-1 rounded-md bg-[#e7eff1] p-1 dark:bg-[#171717]">
                            @php
                                $directCategories = $activeCategories->take(3);
                                $otherCategories = $activeCategories->slice(3);
                                $selectedOtherCategory = $otherCategories->firstWhere('uuid', $selection);
                                $tabBase = 'inline-flex min-w-0 max-w-full items-center gap-2 rounded border px-4 py-1.5 text-sm font-medium transition-colors focus-visible:outline-2 focus-visible:outline-offset-2';
                                $tabActive = 'border-[#c6c6ce] bg-white text-black shadow-sm dark:border-[#303030] dark:bg-black dark:text-white';
                                $tabInactive = 'border-transparent text-[#45464e] hover:bg-white/60 hover:text-black dark:text-neutral-300 dark:hover:bg-[#262626] dark:hover:text-white';
                            @endphp
                            <a href="{{ route('tenant.admin.storefront.templates', ['page' => 'home'], absolute: false) }}" @if ($selection === 'home') aria-current="page" @endif class="{{ $tabBase }} {{ $selection === 'home' ? $tabActive : $tabInactive }}">Page Accueil</a>
                            @foreach ($directCategories as $category)
                                <a href="{{ route('tenant.admin.storefront.templates', ['page' => $category->uuid], absolute: false) }}" @if ($selection === $category->uuid) aria-current="page" @endif class="{{ $tabBase }} {{ $selection === $category->uuid ? $tabActive : $tabInactive }}" title="{{ $category->name }}"><span class="max-w-[14rem] truncate">{{ $category->name }}</span></a>
                            @endforeach
                            @if ($otherCategories->isNotEmpty())
                                <details class="relative min-w-0 max-w-full">
                                    <summary class="{{ $tabBase }} {{ $selectedOtherCategory ? $tabActive : $tabInactive }} cursor-pointer list-none [&::-webkit-details-marker]:hidden">
                                        <span class="max-w-[14rem] truncate">{{ $selectedOtherCategory?->name ?? 'Autres catégories' }}</span>
                                        <flux:icon.chevron-down class="size-4 shrink-0" />
                                    </summary>
                                    <div class="absolute left-0 top-full z-20 mt-1 max-h-72 w-64 max-w-[calc(100vw-3rem)] overflow-y-auto rounded-md border border-[#c6c6ce] bg-white p-1 shadow-lg dark:border-[#303030] dark:bg-[#101010]">
                                        @foreach ($otherCategories as $category)
                                            @php
                                                $parents = []; $ancestor = $category;
                                                while ($ancestor->parent_id && !isset($parents[$ancestor->parent_id]) && $categoriesById->has($ancestor->parent_id)) {
                                                    $ancestor = $categoriesById->get($ancestor->parent_id);
                                                    $parents[$ancestor->id] = $ancestor->name;
                                                }
                                            @endphp
                                            <a href="{{ route('tenant.admin.storefront.templates', ['page' => $category->uuid], absolute: false) }}" @if ($selection === $category->uuid) aria-current="page" @endif class="block break-words rounded px-3 py-2 text-sm {{ $selection === $category->uuid ? 'bg-[#e7eff1] font-semibold text-black dark:bg-[#262626] dark:text-white' : 'text-[#45464e] hover:bg-[#e7eff1] dark:text-neutral-300 dark:hover:bg-[#262626]' }}">{{ implode(' / ', array_reverse($parents)) }}{{ $parents ? ' / ' : '' }}{{ $category->name }}</a>
                                        @endforeach
                                    </div>
                                </details>
                            @endif
                        </nav>
                    </div>
                    @if ($isCategory)
                        <div class="flex flex-wrap items-center justify-between gap-3 border-t border-[#c6c6ce] pt-3 text-sm dark:border-[#303030]">
                            <p><span class="font-semibold">{{ $selectedCategory?->name }}</span> · {{ $inherited ? 'Modèle hérité' : 'Modèle personnalisé' }} @if ($rendered) : {{ $rendered['name'] }} @endif</p>
                            @if (!$inherited && $canApplyTemplates && !$conflict)
                                <form method="POST" action="{{ route('tenant.admin.storefront.templates.update', absolute: false) }}">
                                    @csrf @method('PUT')
                                    <input type="hidden" name="version" value="{{ $draft->version }}">
                                    <input type="hidden" name="published_version" value="{{ $published->version }}">
                                    <input type="hidden" name="page" value="{{ $selection }}">
                                    <button type="submit" class="rounded-md border border-[#c6c6ce] px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] dark:border-[#303030] dark:hover:bg-[#171717]">Utiliser le modèle par défaut</button>
                                </form>
                            @endif
                        </div>
                    @endif
                </section>
                <div class="flex flex-wrap items-center gap-2 rounded-md border border-[#c6c6ce] bg-[#e7eff1] p-3 text-sm text-[#45464e] dark:border-[#303030] dark:bg-[#171717] dark:text-neutral-300">
                    <flux:icon.information-circle class="size-4 shrink-0" />
                    <span>Appliquer enregistre immédiatement le modèle sélectionné. Aucun autre contenu ni template n’est publié.</span>
                </div>
                @if (!$canApplyTemplates)<p role="status" class="text-sm text-[#45464e] dark:text-neutral-300">L’application exige les droits de modification des templates et de publication, ainsi qu’une version publiée disponible.</p>@endif
                @if (!$canPreviewTemplates)<p role="status" class="text-sm text-[#45464e] dark:text-neutral-300">La prévisualisation exige le droit correspondant et une version publiée disponible.</p>@endif
                @if ($conflict)<p role="alert" class="rounded-md border border-amber-400 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-[#171717] dark:text-amber-200">Un ancien brouillon de ce modèle diffère de la version publiée. L’application est bloquée pour conserver ces modifications. Ne supprimez pas le brouillon sans vérification.</p>@endif
                @if ($rendered && $rendered['id'] !== $selected)<p role="status" class="rounded-md border border-amber-400 p-3 text-sm">Le modèle enregistré « {{ $selected }} » est indisponible. La vitrine utilise {{ $rendered['name'] }} en secours, sans modifier la sélection enregistrée.</p>@endif
                <div class="grid min-w-0 grid-cols-1 gap-6 @min-[660px]:grid-cols-2">
                    @forelse ($models as $template)
                        @php
                            $active = $selected === $template['id'];
                            $fallback = !$active && $rendered && $rendered['id'] === $template['id'];
                            $alreadyApplied = $active && !$inherited;
                        @endphp
                        <article class="flex min-w-0 flex-col gap-4 rounded-[10px] border bg-white p-5 dark:bg-[#101010] {{ $active ? 'border-black ring-1 ring-black dark:border-white dark:ring-white' : 'border-[#c6c6ce] dark:border-[#303030]' }}">
                            <header class="flex flex-wrap items-start justify-between gap-2">
                                <div class="min-w-0 flex-1 space-y-1">
                                    <h2 class="text-base font-semibold">{{ $template['name'] }}</h2>
                                    <p class="text-sm text-[#45464e] dark:text-neutral-300">{{ $template['description'] }} — version {{ $template['version'] }}</p>
                                </div>
                                @if ($active)<span class="rounded-full bg-[#dcfce7] px-2.5 py-1 text-xs font-medium text-[#14532d] dark:bg-green-950 dark:text-green-200">{{ $inherited ? 'Modèle hérité' : 'Template actif' }}</span>@elseif ($fallback)<span class="rounded-full border border-[#c6c6ce] px-2.5 py-1 text-xs dark:border-[#303030]">Rendu de secours</span>@endif
                            </header>
                            <div class="flex min-w-0 flex-col items-center justify-center gap-1 overflow-hidden rounded-md border border-[#c6c6ce] bg-[#e7eff1] p-3 dark:border-[#303030] dark:bg-[#171717]">
                                <img src="{{ asset($template['thumbnail']) }}" alt="Miniature de {{ $template['name'] }}" loading="lazy" class="h-40 w-full object-contain">
                                @if ($template['thumbnail'] === 'images/storefront/classic.svg' && $template['id'] !== 'classic')<span class="text-xs text-[#45464e] dark:text-neutral-300">Miniature générique</span>@endif
                            </div>
                            <footer class="mt-auto flex flex-wrap items-center justify-end gap-2 border-t border-[#c6c6ce] pt-3 dark:border-[#303030]">
                                @if ($previewAvailable)
                                    <form method="GET" action="{{ route('tenant.admin.storefront.preview', absolute: false) }}" target="_blank" rel="noopener">
                                        <input type="hidden" name="template_preview" value="1">
                                        <input type="hidden" name="preview_family" value="{{ $family }}">
                                        <input type="hidden" name="candidate" value="{{ $template['id'] }}">
                                        @if ($exampleCategory)<input type="hidden" name="category" value="{{ $exampleCategory->uuid }}">@endif
                                        <button type="submit" class="rounded-md border border-[#c6c6ce] px-4 py-2 text-sm font-medium hover:bg-[#e7eff1] dark:border-[#303030] dark:hover:bg-[#171717]">Prévisualiser</button>
                                    </form>
                                @elseif ($canPreviewTemplates)
                                    <button type="button" disabled title="Aperçu indisponible pour cette page" class="rounded-md border border-[#c6c6ce] px-4 py-2 text-sm opacity-40 dark:border-[#303030]">Prévisualiser</button>
                                @endif
                                @if ($canApplyTemplates)
                                    <form method="POST" action="{{ route('tenant.admin.storefront.templates.update', absolute: false) }}" x-data="{ sending: false }" x-on:submit="if (sending) { $event.preventDefault(); } else { sending = true; }">
                                        @csrf @method('PUT')
                                        <input type="hidden" name="version" value="{{ $draft->version }}">
                                        <input type="hidden" name="published_version" value="{{ $published->version }}">
                                        <input type="hidden" name="page" value="{{ $selection }}">
                                        <input type="hidden" name="template" value="{{ $template['id'] }}">
                                        <button type="submit" @disabled($alreadyApplied || $conflict) x-bind:disabled="sending || @js($alreadyApplied || $conflict)" class="rounded-md bg-black px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-[#0e1a38] disabled:cursor-not-allowed disabled:opacity-40 dark:bg-white dark:text-black dark:hover:bg-neutral-200">{{ $alreadyApplied ? 'Actif' : 'Appliquer' }}</button>
                                    </form>
                                @endif
                            </footer>
                        </article>
                    @empty
                        <p class="rounded-md border border-[#c6c6ce] p-4 dark:border-[#303030]">Aucun modèle disponible pour cette famille.</p>
                    @endforelse
                </div>
            </div>
        @endif
        @if (in_array($section, ['En-tête', 'Pied de page'], true))
            @php
                $layoutFamily = $section === 'En-tête' ? 'header' : 'footer';
                $layoutField = $layoutFamily.'_template';
                $selectedLayout = $published?->{$layoutField};
                $draftLayout = $draft->{$layoutField};
                $conflict = $published !== null && $draftLayout !== $selectedLayout;
                $canApplyLayout = $published !== null && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.'.$layoutFamily.'.update') && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.publish');
                $canPreviewLayout = $published !== null && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.preview');
                $rendered = $selectedLayout !== null ? $registry->forDisplay($layoutFamily, $selectedLayout) : null;
                $layoutPreviewId = $layoutCandidate ?? $rendered['id'] ?? 'classic';
                $previewModel = $registry->forDisplay($layoutFamily, $layoutPreviewId);
                $layoutModels = collect($registry->forFamily($layoutFamily))->sortBy(fn ($model) => array_search($model['id'], ['classic', 'contrast', 'editorial', 'minimal'], true) === false ? 4 : array_search($model['id'], ['classic', 'contrast', 'editorial', 'minimal'], true));
                $layoutPreviewUrl = route('tenant.admin.storefront.preview', ['preview_family' => $layoutFamily, 'candidate' => $layoutPreviewId, 'template_preview' => 1], absolute: false);
                $publicContacts = array_values(array_filter(array_map(fn ($key) => $layoutProfile[$key] ?? null, ['contact_email', 'contact_phone', 'contact_whatsapp']), fn ($value) => is_string($value) && $value !== ''));
                $publicAddresses = array_values(array_filter(array_map(fn ($address) => $address['payload']['address'] ?? null, $layoutProfile['addresses'] ?? []), fn ($value) => is_string($value) && $value !== ''));
                $layoutName = $layoutProfile['shop_name'] ?? $shop->shop_name;
            @endphp
            <div class="@container min-w-0 overflow-hidden rounded-[10px] border border-[#c6c6ce] bg-[#f2fbfd] text-[#151d1f] dark:border-[#303030] dark:bg-black dark:text-white" x-data="{ viewport: 'desktop' }">
                <header class="flex flex-wrap items-center justify-between gap-4 border-b border-[#c6c6ce] bg-white px-4 py-4 sm:px-6 dark:border-[#303030] dark:bg-[#101010]">
                    <div class="min-w-0 space-y-1">
                        <h1 class="text-2xl font-bold tracking-tight">{{ $section }}</h1>
                        <p class="text-sm text-[#45464e] dark:text-neutral-300">{{ $layoutFamily === 'header' ? 'Sélectionnez le modèle de navigation affiché en haut de toutes vos pages.' : 'Choisissez le modèle de pied de page et les coordonnées affichées sur votre boutique.' }}</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        @if (\App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.profile.view') && ($layoutFamily === 'footer' || \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.branding.update')))
                            <a class="inline-flex items-center gap-2 rounded-md border border-[#c6c6ce] px-4 py-2 text-sm font-medium hover:bg-[#e7eff1] dark:border-[#303030] dark:hover:bg-[#171717]" href="{{ route($layoutFamily === 'header' ? 'tenant.admin.storefront.identity' : 'tenant.admin.shop.profile', absolute: false) }}"><flux:icon.building-storefront class="size-4 shrink-0" />{{ $layoutFamily === 'header' ? 'Modifier le logo' : 'Consulter le profil de la boutique' }}</a>
                        @endif
                        @if ($canPreviewLayout)
                            <a href="{{ $layoutPreviewUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-2 rounded-md border border-[#c6c6ce] px-4 py-2 text-sm font-medium hover:bg-[#e7eff1] dark:border-[#303030] dark:hover:bg-[#171717]"><flux:icon.eye class="size-4 shrink-0" />Prévisualiser</a>
                        @endif
                    </div>
                </header>
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-[#c6c6ce] bg-[#e7eff1] px-4 py-2.5 sm:px-6 dark:border-[#303030] dark:bg-[#171717]">
                    <div class="flex min-w-0 flex-1 items-start gap-2 text-sm text-[#45464e] dark:text-neutral-300"><flux:icon.information-circle class="mt-0.5 size-4 shrink-0" /><p>Appliquer actualise uniquement {{ $layoutFamily === 'header' ? 'l’en-tête' : 'le pied de page' }} de toutes les pages de votre boutique.</p></div>
                    @if ($canPreviewLayout)
                        <div class="flex flex-wrap items-center gap-1 rounded border border-[#c6c6ce] bg-white p-1 dark:border-[#303030] dark:bg-black" role="group" aria-label="Taille de l’aperçu">
                            @foreach (['desktop' => 'Ordinateur', 'tablet' => 'Tablette', 'mobile' => 'Mobile'] as $size => $label)
                                <button type="button" x-on:click="viewport = @js($size)" x-bind:aria-pressed="viewport === @js($size)" x-bind:class="viewport === @js($size) ? 'bg-black text-white dark:bg-white dark:text-black' : 'text-[#45464e] hover:bg-[#e7eff1] dark:text-neutral-300 dark:hover:bg-[#262626]'" class="inline-flex items-center gap-1.5 rounded px-2.5 py-1.5 text-xs font-medium">
                                    @if ($size === 'desktop')<flux:icon.computer-desktop class="size-4" />@elseif ($size === 'tablet')<flux:icon.device-tablet class="size-4" />@else<flux:icon.device-phone-mobile class="size-4" />@endif {{ $label }}
                                </button>
                            @endforeach
                        </div>
                    @endif
                </div>
                <div class="mx-auto max-w-6xl space-y-4 p-4 sm:p-6">
                    @if (!$canApplyLayout)<p role="status" class="text-sm text-[#45464e] dark:text-neutral-300">L’application exige le droit de modification, le droit de publication et une version publiée disponible.</p>@endif
                    @if (!$canPreviewLayout)<p role="status" class="text-sm text-[#45464e] dark:text-neutral-300">La prévisualisation exige le droit correspondant et une version publiée disponible.</p>@endif
                    @if ($conflict)<p role="alert" class="rounded-md border border-amber-400 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-900 dark:bg-[#171717] dark:text-amber-200">Un choix non publié existe pour ce modèle : « {{ $draftLayout }} ». Confirmez son remplacement sur la carte concernée. Les autres modifications restent conservées.</p>@endif
                    @if ($rendered && $rendered['id'] !== $selectedLayout)<p role="status" class="rounded-md border border-amber-400 p-3 text-sm">Le modèle enregistré « {{ $selectedLayout }} » est indisponible. La vitrine utilise {{ $rendered['name'] }} en secours.</p>@endif
                    <div class="grid min-w-0 grid-cols-1 gap-6 @min-[660px]:grid-cols-2">
                        @forelse ($layoutModels as $template)
                            @php
                                $active = $selectedLayout === $template['id'];
                                $fallback = !$active && $rendered && $rendered['id'] === $template['id'];
                                $alreadyApplied = $active && !$conflict;
                                $style = $template['style'];
                                $centered = $style['alignment'] === 'center';
                                $compact = $style['spacing'] === 'compact';
                                $darkModel = $style['colour'] === 'dark';
                                $sampleColors = $darkModel ? 'border-[#303030] bg-[#101010] text-white' : 'border-[#c6c6ce] bg-white text-[#151d1f]';
                                $sampleMuted = $darkModel ? 'text-neutral-300' : 'text-[#45464e]';
                            @endphp
                            <article class="flex min-w-0 flex-col gap-4 rounded-[10px] border bg-white p-4 sm:p-6 dark:bg-[#101010] {{ $active ? 'border-black ring-1 ring-black dark:border-white dark:ring-white' : 'border-[#c6c6ce] dark:border-[#303030]' }}">
                                <header class="flex flex-wrap items-start justify-between gap-2">
                                    <div class="min-w-0 flex-1 space-y-1"><h2 class="text-base font-semibold">{{ $template['name'] }}</h2><p class="text-sm text-[#45464e] dark:text-neutral-300">{{ $template['description'] }} — version {{ $template['version'] }}</p></div>
                                    @if ($active)<span class="rounded-full border border-[#c6c6ce] bg-[#e1eaec] px-2.5 py-1 text-xs font-medium dark:border-[#303030] dark:bg-[#262626]">Template actif</span>@elseif ($fallback)<span class="rounded-full border border-[#c6c6ce] px-2.5 py-1 text-xs dark:border-[#303030]">Rendu de secours</span>@endif
                                </header>
                                @if ($canPreviewLayout)
                                    <div class="flex min-w-0 flex-1 flex-col justify-center rounded-md border border-[#c6c6ce] bg-[#e7eff1] p-3 sm:p-4 dark:border-[#303030] dark:bg-[#171717]">
                                        <div class="mx-auto w-full min-w-0 rounded border {{ $sampleColors }}" x-bind:class="viewport === 'mobile' ? 'max-w-[240px]' : (viewport === 'tablet' ? 'max-w-[340px]' : 'max-w-full')">
                                            @if ($layoutFamily === 'header')
                                                <div class="flex min-w-0 flex-wrap items-center gap-2 px-3 {{ $compact ? 'py-2' : 'py-3' }} {{ $centered ? 'flex-col justify-center text-center' : 'justify-between' }}" x-bind:class="viewport === 'mobile' ? 'flex-col items-center text-center' : ''">
                                                    <div class="flex min-w-0 items-center gap-2 {{ ($style['logo_position'] ?? 'left') === 'right' ? 'order-last flex-row-reverse' : '' }}">
                                                        @if (!empty($layoutProfile['logo_url']))<img src="{{ $layoutProfile['logo_url'] }}" alt="" class="{{ $compact ? 'size-5' : 'size-7' }} shrink-0 object-contain">@endif
                                                        <span class="max-w-[12rem] truncate text-xs font-semibold {{ ($style['font'] ?? 'sans') === 'serif' ? 'font-serif' : '' }}" title="{{ $layoutName }}">{{ $layoutName }}</span>
                                                    </div>
                                                    <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 text-[11px] {{ $sampleMuted }} {{ $centered ? 'justify-center' : '' }}" x-bind:class="viewport === 'mobile' ? 'justify-center' : ''">
                                                        <span>Accueil</span>
                                                        @if (!$compact)@foreach (array_slice($layoutNavigation, 0, 2) as $navItem)<span class="max-w-[8rem] truncate">{{ $navItem['name'] }}</span>@endforeach @endif
                                                        @if ($compact || count($layoutNavigation) > 2)<span class="inline-flex items-center gap-1"><flux:icon.bars-3 class="size-3" />Menu</span>@endif
                                                    </div>
                                                </div>
                                            @else
                                                @if ($compact)
                                                    <div class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-[11px]" x-bind:class="viewport === 'mobile' ? 'flex-col text-center' : ''"><span class="min-w-0 break-words font-medium">{{ $layoutName }}</span><span class="min-w-0 break-all {{ $sampleMuted }}">{{ $publicContacts[0] ?? 'Administrer ma boutique' }}</span></div>
                                                @elseif ($centered)
                                                    <div class="space-y-1 px-3 py-3 text-center text-[11px]"><p class="break-words font-serif text-xs font-semibold">{{ $layoutName }}</p>@if (!empty($layoutProfile['description']))<p class="line-clamp-2 break-words {{ $sampleMuted }}">{{ $layoutProfile['description'] }}</p>@endif @if ($publicContacts)<p class="break-all {{ $sampleMuted }}">{{ $publicContacts[0] }}</p>@endif<span class="{{ $sampleMuted }}">Administrer ma boutique</span></div>
                                                @else
                                                    <div class="grid min-w-0 grid-cols-3 gap-3 p-3 text-[11px]" x-bind:class="viewport === 'mobile' ? '!grid-cols-1 text-center' : ''">
                                                        <div class="min-w-0 space-y-1"><p class="break-words font-semibold">{{ $layoutName }}</p>@if ($publicAddresses)<p class="line-clamp-2 break-words {{ $sampleMuted }}">{{ $publicAddresses[0] }}</p>@elseif (!empty($layoutProfile['description']))<p class="line-clamp-2 break-words {{ $sampleMuted }}">{{ $layoutProfile['description'] }}</p>@endif</div>
                                                        <div class="min-w-0 space-y-1"><p class="font-semibold">Boutique</p><p class="break-words {{ $sampleMuted }}">Administrer ma boutique</p></div>
                                                        <div class="min-w-0 space-y-1"><p class="font-semibold">Contact</p><p class="break-all {{ $sampleMuted }}">{{ $publicContacts[0] ?? 'Non renseigné' }}</p></div>
                                                    </div>
                                                @endif
                                            @endif
                                        </div>
                                    </div>
                                @endif
                                <footer class="mt-auto border-t border-[#c6c6ce] pt-3 dark:border-[#303030]">
                                    @if ($canApplyLayout)
                                        <form method="POST" action="{{ route('tenant.admin.storefront.'.$layoutFamily.'.update', absolute: false) }}" class="space-y-2" x-data="{ sending: false }" x-on:submit="if (sending) { $event.preventDefault(); } else { sending = true; }">
                                            @csrf @method('PUT')
                                            <input type="hidden" name="version" value="{{ $draft->version }}">
                                            <input type="hidden" name="published_version" value="{{ $published->version }}">
                                            <input type="hidden" name="template" value="{{ $template['id'] }}">
                                            @if ($conflict)<label class="flex items-start gap-2 text-sm"><input type="checkbox" required name="replace_draft" value="1" class="mt-1"><span>Remplacer uniquement le choix en attente de ce modèle.</span></label>@endif
                                            <div class="flex flex-wrap items-center justify-end gap-2">
                                                @if ($canPreviewLayout)<a href="{{ route('tenant.admin.storefront.'.$layoutFamily, ['candidate' => $template['id']], absolute: false) }}#layout-preview" class="rounded-md border border-[#c6c6ce] px-4 py-2 text-sm font-medium hover:bg-[#e7eff1] dark:border-[#303030] dark:hover:bg-[#171717]">Prévisualiser</a>@endif
                                                <button type="submit" @disabled($alreadyApplied) x-bind:disabled="sending || @js($alreadyApplied)" class="rounded-md bg-black px-4 py-2 text-sm font-semibold text-white hover:bg-[#0e1a38] disabled:cursor-not-allowed disabled:opacity-40 dark:bg-white dark:text-black dark:hover:bg-neutral-200">{{ $alreadyApplied ? 'Actif' : 'Appliquer' }}</button>
                                            </div>
                                        </form>
                                    @elseif ($canPreviewLayout)
                                        <div class="flex justify-end"><a href="{{ route('tenant.admin.storefront.'.$layoutFamily, ['candidate' => $template['id']], absolute: false) }}#layout-preview" class="rounded-md border border-[#c6c6ce] px-4 py-2 text-sm font-medium hover:bg-[#e7eff1] dark:border-[#303030] dark:hover:bg-[#171717]">Prévisualiser</a></div>
                                    @endif
                                </footer>
                            </article>
                        @empty
                            <p class="rounded-md border border-[#c6c6ce] p-4 dark:border-[#303030]">Aucun modèle disponible.</p>
                        @endforelse
                    </div>
                    @if ($canPreviewLayout)
                        <p class="text-xs text-[#45464e] dark:text-neutral-300">Les cartes présentent un aperçu simplifié avec les informations publiques de votre boutique. « Prévisualiser » affiche le rendu réel du modèle, sans le publier.</p>
                        <details id="layout-preview" class="min-w-0 rounded-[10px] border border-[#c6c6ce] bg-white p-4 dark:border-[#303030] dark:bg-[#101010]" @if ($layoutCandidate !== null) open @endif>
                            <summary class="cursor-pointer text-sm font-semibold">Aperçu réel · {{ $previewModel['name'] }}</summary>
                            <div class="mt-4 space-y-3">
                                <p class="text-xs text-[#45464e] dark:text-neutral-300">{{ $layoutPreviewId === $selectedLayout ? 'Version publiée' : 'Prévisualisation du modèle, sans publication' }}</p>
                                <div class="mx-auto w-full min-w-0 overflow-hidden rounded-md border border-[#c6c6ce] bg-white dark:border-[#303030]" x-bind:class="viewport === 'mobile' ? 'max-w-[390px]' : (viewport === 'tablet' ? 'max-w-[768px]' : 'max-w-full')">
                                    <iframe title="{{ $layoutFamily === 'header' ? 'Aperçu privé de l’en-tête' : 'Aperçu privé du pied de page' }}" loading="lazy" sandbox="allow-same-origin" class="block h-[70vh] min-h-[420px] w-full border-0 bg-white" src="{{ $layoutPreviewUrl }}"></iframe>
                                </div>
                            </div>
                        </details>
                    @endif
                </div>
            </div>
        @endif
        @endif
    </div>
</x-tenant::layouts.app>

<x-tenant::layouts.app :title="$section" :shop-name="$shop->shop_name">
    <div class="mx-auto {{ $section === 'Vue de la boutique' ? 'max-w-none' : ($section === 'Templates' ? 'max-w-6xl min-w-0' : 'max-w-4xl') }} space-y-6">
        @if (! in_array($section, ['Vue de la boutique', 'Templates'], true) || $draft === null)<flux:heading size="xl">{{ $section }}</flux:heading>@endif
        @if (session('status'))<flux:callout>{{ session('status') }}</flux:callout>@endif
        @if ($errors->any())<div role="alert" class="text-red-600">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        @if ($draft === null)
            <p>La configuration de la vitrine n’est pas encore initialisée.</p>
            @if (\App\Services\Tenant\Authorization\TenantAccess::canInitializeStorefront($actor))
                <form method="POST" action="{{ route('tenant.admin.storefront.initialize', absolute: false) }}">@csrf <flux:button type="submit">Initialiser</flux:button></form>
            @endif
        @else
        @if ($published === null)<div role="alert" class="rounded-md border border-amber-500 p-3">La version publiée est indisponible. Contactez l’administration avant de modifier la vitrine.</div>@endif
        @if (! in_array($section, ['Vue de la boutique', 'Templates'], true) && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.preview'))
            <a class="underline" href="{{ route('tenant.admin.storefront.preview', absolute: false) }}">Prévisualiser le brouillon</a>
        @endif
        @if ($section === 'Vue de la boutique')
            @include('tenant.pages.admin.storefront.editor')
        @endif
        @if ($section === 'Templates')
            @php
                $canApplyTemplates = $published !== null && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.templates.update') && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.publish');
                $canPreviewTemplates = $published !== null && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.preview');
                $isCategory = ! in_array($selection, ['home', 'category-default'], true);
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
                $exampleCategory = $isCategory ? $selectedCategory : ($previewCategory ?? null);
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
                        <nav aria-label="Type de page" class="flex min-w-0 flex-wrap items-center gap-1 rounded-md bg-[#e7eff1] p-1 dark:bg-[#171717]">
                            @foreach (['home' => 'Page Accueil', 'category-default' => 'Catégories par défaut'] as $target => $label)
                                <a href="{{ route('tenant.admin.storefront.templates', ['page' => $target], absolute: false) }}" @if ($selection === $target) aria-current="page" @endif class="rounded px-4 py-1.5 text-sm font-medium {{ $selection === $target ? 'border border-[#c6c6ce] bg-white text-black dark:border-[#303030] dark:bg-black dark:text-white' : 'text-[#45464e] hover:text-black dark:text-neutral-300 dark:hover:text-white' }}">{{ $label }}</a>
                            @endforeach
                        </nav>
                        <form method="GET" action="{{ route('tenant.admin.storefront.templates', absolute: false) }}" class="flex min-w-0 flex-wrap items-center gap-2">
                            <select name="page" aria-label="Choisir une catégorie" required class="max-w-full min-w-0 rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm dark:border-[#303030] dark:bg-[#101010] dark:text-white">
                                <option value="" disabled @selected(!$isCategory)>Choisir une catégorie</option>
                                @foreach ($activeCategories as $category)
                                    @php
                                        $parents = []; $ancestor = $category;
                                        while ($ancestor->parent_id && !isset($parents[$ancestor->parent_id]) && $categoriesById->has($ancestor->parent_id)) {
                                            $ancestor = $categoriesById->get($ancestor->parent_id);
                                            $parents[$ancestor->id] = $ancestor->name;
                                        }
                                    @endphp
                                    <option value="{{ $category->uuid }}" @selected($selection === $category->uuid)>{{ implode(' / ', array_reverse($parents)) }}{{ $parents ? ' / ' : '' }}{{ $category->name }}</option>
                                @endforeach
                            </select>
                            <button type="submit" @disabled($activeCategories->isEmpty()) class="rounded-md border border-[#c6c6ce] px-3 py-2 text-sm font-medium hover:bg-[#e7eff1] disabled:opacity-40 dark:border-[#303030] dark:hover:bg-[#171717]">Afficher</button>
                        </form>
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
                    @elseif ($selection === 'category-default')
                        <p class="text-sm text-[#45464e] dark:text-neutral-300">Ce modèle s’applique aux catégories sans personnalisation. Les modèles particuliers restent inchangés.</p>
                        @if ($canPreviewTemplates && $activeCategories->isNotEmpty())
                            <form method="GET" action="{{ route('tenant.admin.storefront.templates', absolute: false) }}" class="flex flex-wrap items-center gap-2">
                                <input type="hidden" name="page" value="category-default">
                                <label for="template-preview-category" class="text-sm">Catégorie pour l’aperçu :</label>
                                <select id="template-preview-category" name="preview_category" required class="max-w-full rounded-md border border-[#c6c6ce] bg-white px-3 py-2 text-sm dark:border-[#303030] dark:bg-[#101010] dark:text-white">
                                    <option value="" disabled @selected($exampleCategory === null)>Choisir une catégorie réelle</option>
                                    @foreach ($activeCategories as $category)<option value="{{ $category->uuid }}" @selected($exampleCategory?->uuid === $category->uuid)>{{ $category->name }}</option>@endforeach
                                </select>
                                <button type="submit" class="rounded-md border border-[#c6c6ce] px-3 py-2 text-sm hover:bg-[#e7eff1] dark:border-[#303030] dark:hover:bg-[#171717]">Utiliser pour l’aperçu</button>
                            </form>
                        @elseif ($activeCategories->isEmpty())
                            <p class="text-sm text-[#45464e] dark:text-neutral-300">Aucune catégorie active disponible pour l’aperçu. Vous pouvez néanmoins appliquer un modèle par défaut.</p>
                        @endif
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
                                    <button type="button" disabled title="Choisissez une catégorie pour l’aperçu" class="rounded-md border border-[#c6c6ce] px-4 py-2 text-sm opacity-40 dark:border-[#303030]">Prévisualiser</button>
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
            @php($layoutFamily = $section === 'En-tête' ? 'header' : 'footer')
            @php($canApplyLayout = \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.'.$layoutFamily.'.update') && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.publish'))
            @php($selectedLayout = ($layoutFamily === 'header' ? $published?->header_template : $published?->footer_template) ?? 'classic')
            @php($canPreviewLayout = \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.preview'))
            @php($layoutPreviewId = $layoutCandidate ?? $registry->forDisplay($layoutFamily, $selectedLayout)['id'])
            @if (!$canApplyLayout)<p>La modification de ce modèle et le droit de publication sont nécessaires pour l’appliquer.</p>@endif
            @if (\App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.profile.view') && ($layoutFamily === 'footer' || \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.branding.update')))
                <a class="underline" href="{{ route('tenant.admin.shop.profile', absolute: false) }}">{{ $layoutFamily === 'header' ? 'Modifier le logo dans le profil' : 'Consulter le profil de la boutique' }}</a>
            @endif
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($registry->forFamily($layoutFamily) as $template)
                    <article class="space-y-3 rounded-lg border p-4">
                        <img src="{{ asset($template['thumbnail']) }}" alt="" class="w-full rounded">
                        <h2 class="font-semibold">{{ $template['name'] }}</h2>
                        <p>{{ $template['description'] }} — version {{ $template['version'] }}</p>
                        @if ($selectedLayout === $template['id'])<p>Template actif</p>@endif
                        @if ($canPreviewLayout)<a class="underline" href="{{ route('tenant.admin.storefront.'.$layoutFamily, ['candidate' => $template['id']], absolute: false) }}">Prévisualiser</a>@endif
                        @if ($canApplyLayout)
                            <form method="POST" action="{{ route('tenant.admin.storefront.'.$layoutFamily.'.update', absolute: false) }}">
                                @csrf @method('PUT') <input type="hidden" name="version" value="{{ $draft->version }}"><input type="hidden" name="published_version" value="{{ $published?->version }}"><input type="hidden" name="template" value="{{ $template['id'] }}">
                                <flux:button type="submit">Appliquer</flux:button>
                            </form>
                        @endif
                    </article>
                @endforeach
            </div>
            @if ($canPreviewLayout)
                <div class="space-y-3" x-data="{ mobile: false }">
                    <div class="flex gap-2"><flux:button type="button" x-on:click="mobile = false">Ordinateur</flux:button><flux:button type="button" x-on:click="mobile = true">Mobile</flux:button></div>
                    <iframe title="{{ $layoutFamily === 'header' ? 'Aperçu privé de l’en-tête' : 'Aperçu privé du pied de page' }}" sandbox="allow-same-origin" class="mx-auto h-[70vh] w-full rounded border bg-white" x-bind:class="mobile ? 'max-w-sm' : 'max-w-full'" src="{{ route('tenant.admin.storefront.preview', ['preview_family' => $layoutFamily, 'candidate' => $layoutPreviewId], absolute: false) }}"></iframe>
                </div>
            @endif
            <p>Le modèle appliqué est immédiatement visible sur la vitrine.</p>
        @endif
        @endif
    </div>
</x-tenant::layouts.app>

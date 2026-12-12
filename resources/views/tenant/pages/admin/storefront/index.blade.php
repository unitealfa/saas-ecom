<x-tenant::layouts.app :title="$section" :shop-name="$shop->shop_name">
    <div class="mx-auto {{ $section === 'Vue de la boutique' ? 'max-w-7xl' : 'max-w-4xl' }} space-y-6">
        <flux:heading size="xl">{{ $section }}</flux:heading>
        @if (session('status'))<flux:callout>{{ session('status') }}</flux:callout>@endif
        @if ($errors->any())<div role="alert" class="text-red-600">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
        @if ($draft === null)
            <p>La configuration de la vitrine n’est pas encore initialisée.</p>
            @if (\App\Services\Tenant\Authorization\TenantAccess::canInitializeStorefront($actor))
                <form method="POST" action="{{ route('tenant.admin.storefront.initialize', absolute: false) }}">@csrf <flux:button type="submit">Initialiser</flux:button></form>
            @endif
        @else
        @if ($section !== 'Vue de la boutique' && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.preview'))
            <a class="underline" href="{{ route('tenant.admin.storefront.preview', absolute: false) }}">Prévisualiser le brouillon</a>
        @endif
        @if ($section === 'Vue de la boutique')
            @include('tenant.pages.admin.storefront.editor')
        @endif
        @if ($section === 'Templates')
            @php
                $isCategory = ! in_array($selection, ['home', 'category-default'], true);
                $family = $selection === 'home' ? 'home' : 'category';
                $categoryPage = $isCategory ? $pages->first(fn ($page) => $page->category?->uuid === $selection) : null;
                $selected = $selection === 'home' ? $draft->home_template : ($isCategory ? ($categoryPage?->template ?? $draft->category_template) : $draft->category_template);
            @endphp
            <form method="GET" action="{{ route('tenant.admin.storefront.templates', absolute: false) }}" class="flex flex-wrap items-end gap-3">
                <label class="block flex-1">Page
                    <select name="page" class="block w-full rounded border p-2">
                        <option value="home" @selected($selection === 'home')>Accueil</option>
                        <option value="category-default" @selected($selection === 'category-default')>Catégories par défaut</option>
                        @foreach ($categories as $category)<option value="{{ $category->uuid }}" @selected($selection === $category->uuid)>{{ $category->name }}{{ $category->is_active ? '' : ' (inactive)' }}</option>@endforeach
                    </select>
                </label>
                <flux:button type="submit">Afficher</flux:button>
            </form>
            @if ($isCategory && $categoryPage?->template === null)<p>Cette catégorie hérite du template global : {{ $draft->category_template }}.</p>@endif
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($registry->forFamily($family) as $template)
                    <article class="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                        <img src="{{ asset($template['thumbnail']) }}" alt="" class="w-full rounded">
                        <h2 class="font-semibold">{{ $template['name'] }}</h2>
                        <p>{{ $template['description'] }} — version {{ $template['version'] }}</p>
                        @if ($selected === $template['id'])<p>Template sélectionné</p>@endif
                        <div class="flex flex-wrap gap-2">
                            @if (\App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.preview'))
                                <form method="GET" action="{{ route('tenant.admin.storefront.preview', absolute: false) }}">
                                    <input type="hidden" name="preview_family" value="{{ $family }}">
                                    <input type="hidden" name="candidate" value="{{ $template['id'] }}">
                                    @if ($isCategory)<input type="hidden" name="category" value="{{ $selection }}">@endif
                                    <flux:button type="submit">Prévisualiser</flux:button>
                                </form>
                            @endif
                            @if (\App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.templates.update'))
                            <form method="POST" action="{{ route('tenant.admin.storefront.templates.update', absolute: false) }}">
                                @csrf @method('PUT') <input type="hidden" name="version" value="{{ $draft->version }}">
                                <input type="hidden" name="page" value="{{ $selection }}"><input type="hidden" name="template" value="{{ $template['id'] }}">
                                <flux:button type="submit">Appliquer</flux:button>
                            </form>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
            @if ($isCategory && $categoryPage?->template !== null && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.templates.update'))
                <form method="POST" action="{{ route('tenant.admin.storefront.templates.update', absolute: false) }}">
                    @csrf @method('PUT') <input type="hidden" name="version" value="{{ $draft->version }}"><input type="hidden" name="page" value="{{ $selection }}">
                    <flux:button type="submit">Restaurer le template hérité</flux:button>
                </form>
            @endif
        @endif
        @if (in_array($section, ['En-tête', 'Pied de page'], true))
            @php($layoutFamily = $section === 'En-tête' ? 'header' : 'footer')
            @php($selectedLayout = $layoutFamily === 'header' ? $draft->header_template : $draft->footer_template)
            @php($canPreviewLayout = \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.preview'))
            @php($layoutPreviewId = $layoutCandidate ?? $registry->forDisplay($layoutFamily, $selectedLayout)['id'])
            @if (\App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.profile.view') && ($layoutFamily === 'footer' || \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.branding.update')))
                <a class="underline" href="{{ route('tenant.admin.shop.profile', absolute: false) }}">{{ $layoutFamily === 'header' ? 'Modifier le logo dans le profil' : 'Consulter le profil de la boutique' }}</a>
            @endif
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($registry->forFamily($layoutFamily) as $template)
                    <article class="space-y-3 rounded-lg border p-4">
                        <img src="{{ asset($template['thumbnail']) }}" alt="" class="w-full rounded">
                        <h2 class="font-semibold">{{ $template['name'] }}</h2>
                        <p>{{ $template['description'] }} — version {{ $template['version'] }}</p>
                        @if ($selectedLayout === $template['id'])<p>Template sélectionné dans le brouillon</p>@endif
                        @if ($canPreviewLayout)<a class="underline" href="{{ route('tenant.admin.storefront.'.$layoutFamily, ['candidate' => $template['id']], absolute: false) }}">Prévisualiser</a>@endif
                        @if (\App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.'.$layoutFamily.'.update'))
                            <form method="POST" action="{{ route('tenant.admin.storefront.'.$layoutFamily.'.update', absolute: false) }}">
                                @csrf @method('PUT') <input type="hidden" name="version" value="{{ $draft->version }}"><input type="hidden" name="template" value="{{ $template['id'] }}">
                                <flux:button type="submit">Sélectionner pour le brouillon</flux:button>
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
            <p>La publication du brouillon depuis Vue de la boutique applique ce modèle à toutes les pages.</p>
        @endif
        @if ($section === 'Pages catégories')
            <form method="GET" action="{{ route('tenant.admin.storefront.categories', absolute: false) }}" class="flex gap-2">
                <label>Rechercher <input class="rounded border p-2" name="search" value="{{ $search }}" maxlength="100"></label>
                <flux:button type="submit">Rechercher</flux:button>
            </form>
            @if (\App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.categories.view'))
                <a class="underline" href="{{ route('tenant.admin.categories.index', absolute: false) }}">Gérer les catégories</a>
            @endif
            @forelse ($categories as $category)
                <div class="rounded border p-4"><strong>{{ $category->name }}</strong>
                    @if ($category->description)<p>{{ $category->description }}</p>@endif
                    @if ($category->parent)<p>Catégorie parente : {{ $category->parent->name }}</p>@endif
                    <p>Produits publics : {{ $category->public_products_count }}</p>
                    @php($page = $pages->first(fn ($item) => $item->category?->uuid === $category->uuid))
                    <p>Template : {{ $page?->template ?? $draft->category_template }}{{ $page?->template === null ? ' (hérité)' : '' }}</p>
                    @if ($category->is_active)
                        <a class="underline" href="{{ route('tenant.admin.storefront.index', ['category' => $category->uuid], absolute: false) }}">Personnaliser</a>
                    @else
                        <span>Inactive</span>
                    @endif
                    @if (\App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.preview'))
                        <a class="underline" href="{{ route('tenant.admin.storefront.preview', ['category' => $category->uuid], absolute: false) }}">Prévisualiser</a>
                    @endif
                </div>
            @empty
                <p>Aucune catégorie active.</p>
            @endforelse
        @endif
        @endif
    </div>
</x-tenant::layouts.app>

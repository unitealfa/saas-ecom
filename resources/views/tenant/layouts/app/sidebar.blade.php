@props(['title' => null, 'shopName' => null, 'userName' => null])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <style>
            .aydra-tenant-sidebar {
                --aydra-nav-surface: #ffffff;
                --aydra-nav-text: #45464e;
                --aydra-nav-heading: #151d1f;
                --aydra-nav-border: #c6c6ce;
                --aydra-nav-hover: #e7eff1;
                --aydra-nav-active: #000000;
                --aydra-nav-on-active: #ffffff;
                --aydra-nav-focus: #4c6079;
                background-color: var(--aydra-nav-surface) !important;
                border-color: var(--aydra-nav-border) !important;
                color: var(--aydra-nav-heading);
            }
            .dark .aydra-tenant-sidebar {
                --aydra-nav-surface: #000000;
                --aydra-nav-text: #bcbcbc;
                --aydra-nav-heading: #f5f5f5;
                --aydra-nav-border: #303030;
                --aydra-nav-hover: #171717;
                --aydra-nav-active: #ffffff;
                --aydra-nav-on-active: #000000;
                --aydra-nav-focus: #ffffff;
            }
            .aydra-tenant-sidebar .aydra-nav-item {
                min-height: 36px;
                border-radius: 6px;
                font-size: 14px;
                font-weight: 500;
                color: var(--aydra-nav-text) !important;
                background-color: transparent !important;
                transition: background-color 120ms ease-out, color 120ms ease-out;
            }
            .aydra-tenant-sidebar .aydra-nav-item:hover {
                color: var(--aydra-nav-heading) !important;
                background-color: var(--aydra-nav-hover) !important;
            }
            .aydra-tenant-sidebar .aydra-nav-item.aydra-nav-active {
                background-color: var(--aydra-nav-active) !important;
                color: var(--aydra-nav-on-active) !important;
                font-weight: 600;
            }
            .aydra-tenant-sidebar .aydra-nav-item svg { color: inherit !important; }
            .aydra-tenant-sidebar .aydra-nav-item:focus-visible {
                outline: 2px solid var(--aydra-nav-focus);
                outline-offset: -2px;
            }
            .aydra-tenant-sidebar .aydra-nav-group > button {
                border-radius: 6px;
                color: var(--aydra-nav-text);
            }
            .aydra-tenant-sidebar .aydra-nav-group-open > button {
                background-color: var(--aydra-nav-hover);
                color: var(--aydra-nav-heading);
            }
            .aydra-tenant-sidebar .aydra-nav-subitem { min-height: 32px; }
            .aydra-tenant-sidebar .aydra-nav-caption { color: var(--aydra-nav-text); }
            .aydra-tenant-sidebar .aydra-nav-rule { border-color: var(--aydra-nav-border); }
            @@media (prefers-reduced-motion: reduce) {
                .aydra-tenant-sidebar .aydra-nav-item { transition: none; }
            }

            .aydra-tenant-main, .aydra-tenant-main > [data-page-content] { min-width: 0; }
            .aydra-appearance-main { padding: 0 !important; min-width: 0; }
            .aydra-appearance-main > [data-page-content] { width: 100%; min-width: 0; }
            .aydra-appearance-main > [data-page-loading] { padding: 24px; }
            .aydra-editor { container-type: inline-size; width: 100%; min-width: 0; }
            .aydra-editor > form { display: flex; flex-direction: column; min-width: 0; }
            .aydra-editor-grid { display: grid; grid-template-columns: minmax(0, 1fr); flex: 1; min-width: 0; }
            .aydra-editor-grid > section { min-width: 0; }
            .aydra-editor iframe { display: block; width: 100%; min-width: 0; }
            .aydra-editor .aydra-preview-shell:fullscreen { max-width: none; border-radius: 0; }
            .aydra-editor .aydra-preview-shell:fullscreen iframe { min-height: 0; flex: 1 1 0%; height: auto; }
            @@container (min-width: 800px) {
                .aydra-editor-grid { grid-template-columns: minmax(260px, 1fr) minmax(0, 2fr); }
                .aydra-editor-controls { border-bottom-width: 0; border-inline-end-width: 1px; }
            }
            @@media (min-width: 1024px) {
                .aydra-editor > form { min-height: 100dvh; }
            }
            @@container (max-width: 479px) {
                .aydra-editor > form > header, .aydra-editor-controls { padding: 16px; }
                .aydra-editor select { max-width: 100%; }
            }
        </style>
    </head>
    <body class="min-h-screen bg-[#f2fbfd] text-[#151d1f] dark:bg-black dark:text-[#f5f5f5]">
        <flux:sidebar sticky collapsible="mobile" class="aydra-tenant-sidebar border-e border-[#c6c6ce] bg-white dark:border-[#303030] dark:bg-black">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" :href="route('tenant.home', absolute: false)" />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            @if ($shopName !== null)
                <div class="aydra-nav-rule min-w-0 border-b px-2 pb-3">
                    <p class="break-words text-sm font-semibold leading-5">{{ $shopName }}</p>
                    <p class="aydra-nav-caption mt-0.5 text-xs">Boutique en ligne</p>
                </div>
            @endif

            <flux:sidebar.nav>
                {{ $navigation ?? '' }}

                <flux:sidebar.item icon="home" :href="route('tenant.dashboard', absolute: false)" :current="request()->routeIs('tenant.dashboard')" class="aydra-nav-item {{ request()->routeIs('tenant.dashboard') ? 'aydra-nav-active' : '' }}">
                    {{ __('Tableau de bord boutique') }}
                </flux:sidebar.item>

                <flux:sidebar.item icon="home" :href="route('tenant.home', absolute: false)" :current="request()->routeIs('tenant.home')" class="aydra-nav-item {{ request()->routeIs('tenant.home') ? 'aydra-nav-active' : '' }}">
                    {{ __('Voir la boutique') }}
                </flux:sidebar.item>

                @if (auth('tenant')->check() && auth('tenant')->user()->can('shop.profile.view'))
                    <flux:sidebar.item icon="building-storefront" :href="route('tenant.admin.shop.profile', absolute: false)" :current="request()->routeIs('tenant.admin.shop.profile')" class="aydra-nav-item {{ request()->routeIs('tenant.admin.shop.profile') ? 'aydra-nav-active' : '' }}">
                        {{ __('Profil de la boutique') }}
                    </flux:sidebar.item>
                @endif

                @can('viewAny', \App\Models\Tenant\Catalog\Category::class)
                    <flux:sidebar.item icon="squares-2x2" :href="route('tenant.admin.categories.index', absolute: false)" :current="request()->routeIs('tenant.admin.categories.*')" class="aydra-nav-item {{ request()->routeIs('tenant.admin.categories.*') ? 'aydra-nav-active' : '' }}">Catégories</flux:sidebar.item>
                @endcan
                @can('viewAny', \App\Models\Tenant\Products\Product::class)
                    <flux:sidebar.item icon="cube" :href="route('tenant.admin.products.index', absolute: false)" :current="request()->routeIs('tenant.admin.products.*')" class="aydra-nav-item {{ request()->routeIs('tenant.admin.products.*') ? 'aydra-nav-active' : '' }}">Produits</flux:sidebar.item>
                @else
                    @can('create', \App\Models\Tenant\Products\Product::class)
                        <flux:sidebar.item icon="cube" :href="route('tenant.admin.products.create', absolute: false)" :current="request()->routeIs('tenant.admin.products.*')" class="aydra-nav-item {{ request()->routeIs('tenant.admin.products.*') ? 'aydra-nav-active' : '' }}">Créer un produit</flux:sidebar.item>
                    @endcan
                @endcan
                @php
                    $canManageContentPages = auth('tenant')->check() && \App\Services\Tenant\Authorization\TenantAccess::allows(auth('tenant')->user(), 'shop.storefront.content.update');
                @endphp
                @if ($canManageContentPages || (auth('tenant')->check() && (\App\Services\Tenant\Authorization\TenantAccess::allows(auth('tenant')->user(), 'shop.storefront.view') || \App\Services\Tenant\Authorization\TenantAccess::allows(auth('tenant')->user(), 'shop.storefront.media.update'))))
                    <flux:sidebar.item icon="document-text" :href="route('tenant.admin.content-pages.index', absolute: false)" :current="request()->routeIs('tenant.admin.content-pages.*')" class="aydra-nav-item {{ request()->routeIs('tenant.admin.content-pages.*') ? 'aydra-nav-active' : '' }}">Pages de contenu</flux:sidebar.item>
                @endif
                @can('update', \App\Models\Tenant\Catalog\Tag::class)
                    <flux:sidebar.item icon="tag" :href="route('tenant.admin.tags.index', absolute: false)" :current="request()->routeIs('tenant.admin.tags.*')" class="aydra-nav-item {{ request()->routeIs('tenant.admin.tags.*') ? 'aydra-nav-active' : '' }}">Étiquettes</flux:sidebar.item>
                @else
                    @can('create', \App\Models\Tenant\Catalog\Tag::class)
                        <flux:sidebar.item icon="tag" :href="route('tenant.admin.tags.create', absolute: false)" :current="request()->routeIs('tenant.admin.tags.*')" class="aydra-nav-item {{ request()->routeIs('tenant.admin.tags.*') ? 'aydra-nav-active' : '' }}">Créer une étiquette</flux:sidebar.item>
                    @endcan
                @endcan

                @php
                    $appearanceActor = auth('tenant')->user();
                    $canViewStorefront = $appearanceActor && \App\Services\Tenant\Authorization\TenantAccess::allows($appearanceActor, 'shop.storefront.view');
                    $canViewIdentity = $appearanceActor && $appearanceActor->can('shop.profile.view');
                @endphp
                @if ($canViewStorefront || $canViewIdentity)
                    <flux:sidebar.group heading="Apparence du site" icon="swatch" expandable :expanded="request()->routeIs('tenant.admin.storefront.*')" class="aydra-nav-group {{ request()->routeIs('tenant.admin.storefront.*') ? 'aydra-nav-group-open' : '' }}">
                        @if ($canViewIdentity)
                            <flux:sidebar.item :href="route('tenant.admin.storefront.identity', absolute: false)" :current="request()->routeIs('tenant.admin.storefront.identity')" class="aydra-nav-item aydra-nav-subitem {{ request()->routeIs('tenant.admin.storefront.identity') ? 'aydra-nav-active' : '' }}">Identité visuelle</flux:sidebar.item>
                        @endif
                        @if ($canViewStorefront)
                            <flux:sidebar.item :href="route('tenant.admin.storefront.index', absolute: false)" :current="request()->routeIs('tenant.admin.storefront.index')" class="aydra-nav-item aydra-nav-subitem {{ request()->routeIs('tenant.admin.storefront.index') ? 'aydra-nav-active' : '' }}">Vue de la boutique</flux:sidebar.item>
                            <flux:sidebar.item :href="route('tenant.admin.storefront.templates', absolute: false)" :current="request()->routeIs('tenant.admin.storefront.templates')" class="aydra-nav-item aydra-nav-subitem {{ request()->routeIs('tenant.admin.storefront.templates') ? 'aydra-nav-active' : '' }}">Templates</flux:sidebar.item>
                            @if (\App\Services\Tenant\Authorization\TenantAccess::allows($appearanceActor, 'shop.storefront.header.update'))
                                <flux:sidebar.item :href="route('tenant.admin.storefront.header', absolute: false)" :current="request()->routeIs('tenant.admin.storefront.header')" class="aydra-nav-item aydra-nav-subitem {{ request()->routeIs('tenant.admin.storefront.header') ? 'aydra-nav-active' : '' }}">En-tête</flux:sidebar.item>
                            @endif
                            @if (\App\Services\Tenant\Authorization\TenantAccess::allows($appearanceActor, 'shop.storefront.footer.update'))
                                <flux:sidebar.item :href="route('tenant.admin.storefront.footer', absolute: false)" :current="request()->routeIs('tenant.admin.storefront.footer')" class="aydra-nav-item aydra-nav-subitem {{ request()->routeIs('tenant.admin.storefront.footer') ? 'aydra-nav-active' : '' }}">Pied de page</flux:sidebar.item>
                            @endif
                        @endif
                    </flux:sidebar.group>
                @endif

                @php
                    $actor = auth('tenant')->user();
                    $showPersonnel = $actor && (
                        $actor->can('viewAny', \App\Models\Tenant\Roles\Role::class)
                        || $actor->can('viewAny', \App\Models\Tenant\Permissions\Permission::class)
                        || $actor->can('viewAny', \App\Models\Tenant\Users\User::class)
                    );
                @endphp
                @can('viewAny', \App\Models\Tenant\Catalog\Category::class)
                    <flux:sidebar.item icon="squares-2x2" :href="route('tenant.admin.categories.index', absolute: false)" :current="request()->routeIs('tenant.admin.categories.*')">Catégories</flux:sidebar.item>
                @endcan
                @can('viewAny', \App\Models\Tenant\Products\Product::class)
                    <flux:sidebar.item icon="cube" :href="route('tenant.admin.products.index', absolute: false)" :current="request()->routeIs('tenant.admin.products.*')">Produits</flux:sidebar.item>
                @else
                    @can('create', \App\Models\Tenant\Products\Product::class)
                        <flux:sidebar.item icon="cube" :href="route('tenant.admin.products.create', absolute: false)" :current="request()->routeIs('tenant.admin.products.*')">Créer un produit</flux:sidebar.item>
                    @endcan
                @endcan
                @can('viewAny', \App\Models\Tenant\Products\ProductVariant::class)
                    <flux:sidebar.item icon="archive-box" :href="route('tenant.admin.stock.index', absolute: false)" :current="request()->routeIs('tenant.admin.stock.*')">Stock</flux:sidebar.item>
                @endcan
                @can('update', \App\Models\Tenant\Catalog\Tag::class)
                    <flux:sidebar.item icon="tag" :href="route('tenant.admin.tags.index', absolute: false)" :current="request()->routeIs('tenant.admin.tags.*')">Étiquettes</flux:sidebar.item>
                @else
                    @can('create', \App\Models\Tenant\Catalog\Tag::class)
                        <flux:sidebar.item icon="tag" :href="route('tenant.admin.tags.create', absolute: false)" :current="request()->routeIs('tenant.admin.tags.*')">Créer une étiquette</flux:sidebar.item>
                    @endcan
                @endcan
                @if ($showPersonnel)
                    <flux:sidebar.group heading="Personnel" icon="user-group" expandable :expanded="request()->routeIs('tenant.admin.roles.*', 'tenant.admin.permissions.*', 'tenant.admin.users.*')" class="aydra-nav-group {{ request()->routeIs('tenant.admin.roles.*', 'tenant.admin.permissions.*', 'tenant.admin.users.*') ? 'aydra-nav-group-open' : '' }}">
                        @can('viewAny', \App\Models\Tenant\Roles\Role::class)
                            <flux:sidebar.item :href="route('tenant.admin.roles.index', absolute: false)" :current="request()->routeIs('tenant.admin.roles.*')" class="aydra-nav-item aydra-nav-subitem {{ request()->routeIs('tenant.admin.roles.*') ? 'aydra-nav-active' : '' }}">Profils et rôles</flux:sidebar.item>
                        @endcan
                        @can('viewAny', \App\Models\Tenant\Permissions\Permission::class)
                            <flux:sidebar.item :href="route('tenant.admin.permissions.index', absolute: false)" :current="request()->routeIs('tenant.admin.permissions.*')" class="aydra-nav-item aydra-nav-subitem {{ request()->routeIs('tenant.admin.permissions.*') ? 'aydra-nav-active' : '' }}">Permissions</flux:sidebar.item>
                        @endcan
                        @can('viewAny', \App\Models\Tenant\Users\User::class)
                            <flux:sidebar.item :href="route('tenant.admin.users.index', absolute: false)" :current="request()->routeIs('tenant.admin.users.*')" class="aydra-nav-item aydra-nav-subitem {{ request()->routeIs('tenant.admin.users.*') ? 'aydra-nav-active' : '' }}">Équipe</flux:sidebar.item>
                        @endcan
                    </flux:sidebar.group>
                @endif
                @if(auth('tenant')->check() && \App\Services\Tenant\Authorization\TenantAccess::isOwner(auth('tenant')->user()))
                    <flux:sidebar.item icon="arrow-left" :href="route('dashboard')" class="aydra-nav-item">Mon espace Aydra</flux:sidebar.item>
                @endif
            </flux:sidebar.nav>

            <flux:spacer />

            <button type="button" x-data x-on:click="$flux.appearance = $flux.dark ? 'light' : 'dark'"
                    x-bind:aria-label="$flux.dark ? 'Activer le mode clair' : 'Activer le mode sombre'"
                    class="aydra-theme-switch flex min-w-0 items-center gap-2 rounded-md border border-[#c6c6ce] px-3 py-2 text-sm font-medium text-[#45464e] hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 dark:border-[#303030] dark:text-[#f5f5f5] dark:hover:bg-[#171717]">
                    <flux:icon.moon class="size-4 shrink-0 dark:hidden" />
                    <flux:icon.sun class="hidden size-4 shrink-0 dark:block" />
                    <span class="dark:hidden">Mode sombre</span><span class="hidden dark:inline">Mode clair</span>
                </button>

            @if (auth('tenant')->check())
                <div class="aydra-nav-rule min-w-0 border-t pt-3">
                    <x-tenant::components.account-summary :name="$userName ?? trim(auth('tenant')->user()->first_name.' '.auth('tenant')->user()->last_name)" />
                </div>
            @endif
        </flux:sidebar>

        <flux:header class="lg:hidden">
            <flux:sidebar.toggle icon="bars-2" inset="left" />
            <flux:spacer />
            <button type="button" x-data x-on:click="$flux.appearance = $flux.dark ? 'light' : 'dark'"
                    x-bind:aria-label="$flux.dark ? 'Activer le mode clair' : 'Activer le mode sombre'"
                    class="aydra-theme-switch shrink-0 flex min-w-0 items-center gap-2 rounded-md border border-[#c6c6ce] px-3 py-2 text-sm font-medium text-[#45464e] hover:bg-[#e7eff1] focus-visible:outline-2 focus-visible:outline-offset-2 dark:border-[#303030] dark:text-[#f5f5f5] dark:hover:bg-[#171717]">
                    <flux:icon.moon class="size-4 shrink-0 dark:hidden" />
                    <flux:icon.sun class="hidden size-4 shrink-0 dark:block" />
                    <span class="sr-only dark:hidden">Mode sombre</span><span class="sr-only hidden dark:inline">Mode clair</span>
                </button>

            @if ($shopName !== null)
                <flux:heading class="truncate">{{ $shopName }}</flux:heading>
            @endif
        </flux:header>

        <flux:main class="aydra-tenant-main min-w-0 {{ request()->routeIs('tenant.admin.storefront.index') ? 'aydra-appearance-main' : '' }}">
            <div data-page-content>
                <x-tenant::components.breadcrumbs />
                {{ $slot }}
            </div>
            <div data-page-loading hidden>
                @include('partials.loading-skeleton')
            </div>
        </flux:main>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @include('partials.flash-toasts')
        @fluxScripts
    </body>
</html>

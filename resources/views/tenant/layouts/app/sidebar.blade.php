@props(['title' => null, 'shopName' => null, 'userName' => null])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
        <meta name="csrf-token" content="{{ csrf_token() }}">
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" :href="route('tenant.home', absolute: false)" />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            @if ($shopName !== null)
                <flux:heading class="break-words px-2">{{ $shopName }}</flux:heading>
            @endif

            <flux:sidebar.nav>
                {{ $navigation ?? '' }}

                <flux:sidebar.item icon="home" :href="route('tenant.dashboard', absolute: false)" :current="request()->routeIs('tenant.dashboard')">
                    {{ __('Tableau de bord boutique') }}
                </flux:sidebar.item>

                <flux:sidebar.item icon="home" :href="route('tenant.home', absolute: false)">
                    {{ __('Voir la boutique') }}
                </flux:sidebar.item>

                @if (auth('tenant')->check() && auth('tenant')->user()->can('shop.profile.view'))
                    <flux:sidebar.item icon="building-storefront" :href="route('tenant.admin.shop.profile', absolute: false)">
                        {{ __('Profil de la boutique') }}
                    </flux:sidebar.item>
                @endif

                @php
                    $appearanceActor = auth('tenant')->user();
                @endphp
                @if ($appearanceActor && \App\Services\Tenant\Authorization\TenantAccess::allows($appearanceActor, 'shop.storefront.view'))
                    <flux:sidebar.group heading="Apparence du site" icon="swatch" expandable :expanded="request()->routeIs('tenant.admin.storefront.*')">
                        <flux:sidebar.item :href="route('tenant.admin.storefront.index', absolute: false)">Vue de la boutique</flux:sidebar.item>
                        <flux:sidebar.item :href="route('tenant.admin.storefront.templates', absolute: false)">Templates</flux:sidebar.item>
                        <flux:sidebar.item :href="route('tenant.admin.storefront.categories', absolute: false)">Pages catégories</flux:sidebar.item>
                        @if (\App\Services\Tenant\Authorization\TenantAccess::allows($appearanceActor, 'shop.storefront.header.update'))
                            <flux:sidebar.item :href="route('tenant.admin.storefront.header', absolute: false)">En-tête</flux:sidebar.item>
                        @endif
                        @if (\App\Services\Tenant\Authorization\TenantAccess::allows($appearanceActor, 'shop.storefront.footer.update'))
                            <flux:sidebar.item :href="route('tenant.admin.storefront.footer', absolute: false)">Pied de page</flux:sidebar.item>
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
                @elsecan('create', \App\Models\Tenant\Products\Product::class)
                    <flux:sidebar.item icon="cube" :href="route('tenant.admin.products.create', absolute: false)" :current="request()->routeIs('tenant.admin.products.*')">Créer un produit</flux:sidebar.item>
                @endcan
                @can('viewAny', \App\Models\Tenant\Products\ProductVariant::class)
                    <flux:sidebar.item icon="archive-box" :href="route('tenant.admin.stock.index', absolute: false)" :current="request()->routeIs('tenant.admin.stock.*')">Stock</flux:sidebar.item>
                @endcan
                @can('update', \App\Models\Tenant\Catalog\Tag::class)
                    <flux:sidebar.item icon="tag" :href="route('tenant.admin.tags.index', absolute: false)" :current="request()->routeIs('tenant.admin.tags.*')">Étiquettes</flux:sidebar.item>
                @elsecan('create', \App\Models\Tenant\Catalog\Tag::class)
                    <flux:sidebar.item icon="tag" :href="route('tenant.admin.tags.create', absolute: false)" :current="request()->routeIs('tenant.admin.tags.*')">Créer une étiquette</flux:sidebar.item>
                @endcan
                @if ($showPersonnel)
                    <flux:sidebar.group heading="Personnel" icon="user-group" expandable :expanded="request()->routeIs('tenant.admin.roles.*', 'tenant.admin.permissions.*', 'tenant.admin.users.*')">
                        @can('viewAny', \App\Models\Tenant\Roles\Role::class)
                            <flux:sidebar.item :href="route('tenant.admin.roles.index', absolute: false)" :current="request()->routeIs('tenant.admin.roles.*')">Profils et rôles</flux:sidebar.item>
                        @endcan
                        @can('viewAny', \App\Models\Tenant\Permissions\Permission::class)
                            <flux:sidebar.item :href="route('tenant.admin.permissions.index', absolute: false)" :current="request()->routeIs('tenant.admin.permissions.*')">Permissions</flux:sidebar.item>
                        @endcan
                        @can('viewAny', \App\Models\Tenant\Users\User::class)
                            <flux:sidebar.item :href="route('tenant.admin.users.index', absolute: false)" :current="request()->routeIs('tenant.admin.users.*')">Équipe</flux:sidebar.item>
                        @endcan
                    </flux:sidebar.group>
                @endif
                @if(auth('tenant')->check() && \App\Services\Tenant\Authorization\TenantAccess::isOwner(auth('tenant')->user()))
                    <flux:sidebar.item icon="arrow-left" :href="route('dashboard')">Mon espace Aydra</flux:sidebar.item>
                @endif
            </flux:sidebar.nav>

            <flux:spacer />

            @if (auth('tenant')->check())
                <x-tenant::components.account-summary :name="$userName ?? trim(auth('tenant')->user()->first_name.' '.auth('tenant')->user()->last_name)" />
            @endif
        </flux:sidebar>

        <flux:header class="lg:hidden">
            <flux:sidebar.toggle icon="bars-2" inset="left" />
            <flux:spacer />

            @if ($shopName !== null)
                <flux:heading class="truncate">{{ $shopName }}</flux:heading>
            @endif
        </flux:header>

        <flux:main>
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

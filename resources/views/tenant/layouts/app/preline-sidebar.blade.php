@props(['shopName' => null, 'userName' => null])

@php
    $actor = auth('tenant')->user();
    $access = \Illuminate\Support\Facades\Gate::forUser($actor);
    $catalog = [];
    $privateCourierQuotaStateReady = \Illuminate\Support\Facades\Schema::connection('tenant')->hasColumn('shipping_providers', 'quota_disabled_at');
    if ($access->allows('viewAny', \App\Models\Tenant\Orders\Order::class)) $catalog[] = ['Commandes', 'shopping-bag', route('tenant.admin.orders.index', absolute: false), request()->routeIs('tenant.admin.orders.*')];
    if ($actor && $privateCourierQuotaStateReady && \Illuminate\Support\Facades\DB::connection('tenant')->table('shipping_providers')->where('user_id', $actor->id)->whereIn('type', [2, 3])->where('is_active', true)->whereNull('quota_disabled_at')->whereNull('deleted_at')->exists()) $catalog[] = ['Mes colis', 'truck', route('tenant.courier.index', absolute: false), request()->routeIs('tenant.courier.*')];
    if ($privateCourierQuotaStateReady && $access->allows('manage', \App\Models\Tenant\Shipping\ShippingProvider::class)) $catalog[] = ['Mes livreurs', 'truck', route('tenant.admin.shipping.couriers.index', absolute: false), request()->routeIs('tenant.admin.shipping.couriers.*')];
    if ($access->allows('viewAny', \App\Models\Tenant\Products\Product::class)) $catalog[] = ['Produits', 'cube', route('tenant.admin.products.index', absolute: false), request()->routeIs('tenant.admin.products.*')];
    elseif ($access->allows('create', \App\Models\Tenant\Products\Product::class)) $catalog[] = ['Créer un produit', 'cube', route('tenant.admin.products.create', absolute: false), request()->routeIs('tenant.admin.products.*')];
    if ($access->allows('viewAny', \App\Models\Tenant\Catalog\Category::class)) $catalog[] = ['Catégories', 'squares-2x2', route('tenant.admin.categories.index', absolute: false), request()->routeIs('tenant.admin.categories.*')];
    if ($access->allows('update', \App\Models\Tenant\Catalog\Tag::class)) $catalog[] = ['Étiquettes', 'tag', route('tenant.admin.tags.index', absolute: false), request()->routeIs('tenant.admin.tags.*')];
    elseif ($access->allows('create', \App\Models\Tenant\Catalog\Tag::class)) $catalog[] = ['Créer une étiquette', 'tag', route('tenant.admin.tags.create', absolute: false), request()->routeIs('tenant.admin.tags.*')];
    if ($access->allows('viewAny', \App\Models\Tenant\Products\ProductVariant::class)) $catalog[] = ['Stock', 'archive-box', route('tenant.admin.stock.index', absolute: false), request()->routeIs('tenant.admin.stock.*')];
    if ($access->allows('viewAny', \App\Models\Tenant\Shipping\CustomerShippingRate::class)) $catalog[] = ['Tarifs de livraison', 'truck', route('tenant.admin.shipping.rates.index', absolute: false), request()->routeIs('tenant.admin.shipping.rates.*')];
    $shop = [];
    if ($actor && (\App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.view') || \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.content.update') || \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.media.update') || \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.publish'))) $shop[] = ['Conditions de vente', 'document-text', route('tenant.admin.content-pages.sales-terms', absolute: false), request()->routeIs('tenant.admin.content-pages.sales-terms*')];
    if ($actor && $actor->can('shop.profile.view')) $shop[] = ['Profil de la boutique', 'building-storefront', route('tenant.admin.shop.profile', absolute: false), request()->routeIs('tenant.admin.shop.profile')];
    if ($actor && (\App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.view')
        || \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.content.update')
        || \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.media.update'))) {
        $shop[] = ['Pages de contenu', 'document-text', route('tenant.admin.content-pages.index', absolute: false), request()->routeIs('tenant.admin.content-pages.*') && ! request()->routeIs('tenant.admin.content-pages.sales-terms*')];
    }
    $appearance = [];
    if ($actor && $actor->can('shop.profile.view')) $appearance[] = ['Identité visuelle', 'paint-brush', route('tenant.admin.storefront.identity', absolute: false), request()->routeIs('tenant.admin.storefront.identity')];
    if ($actor && \App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.view')) {
        $appearance[] = ['Vue de la boutique', 'swatch', route('tenant.admin.storefront.index', absolute: false), request()->routeIs('tenant.admin.storefront.index')];
        $appearance[] = ['Templates', 'squares-plus', route('tenant.admin.storefront.templates', absolute: false), request()->routeIs('tenant.admin.storefront.templates')];
        if (\App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.header.update')) $appearance[] = ['En-tête', 'rectangle-stack', route('tenant.admin.storefront.header', absolute: false), request()->routeIs('tenant.admin.storefront.header')];
        if (\App\Services\Tenant\Authorization\TenantAccess::allows($actor, 'shop.storefront.footer.update')) $appearance[] = ['Pied de page', 'bars-3-bottom-left', route('tenant.admin.storefront.footer', absolute: false), request()->routeIs('tenant.admin.storefront.footer')];
    }
    $team = [];
    if ($access->allows('viewAny', \App\Models\Tenant\Users\User::class)) $team[] = ['Équipe', 'users', route('tenant.admin.users.index', absolute: false), request()->routeIs('tenant.admin.users.*')];
    if ($access->allows('viewAny', \App\Models\Tenant\Roles\Role::class)) $team[] = ['Profils et rôles', 'user-group', route('tenant.admin.roles.index', absolute: false), request()->routeIs('tenant.admin.roles.*')];
    if ($access->allows('viewAny', \App\Models\Tenant\Permissions\Permission::class)) $team[] = ['Permissions', 'key', route('tenant.admin.permissions.index', absolute: false), request()->routeIs('tenant.admin.permissions.*')];
@endphp

<aside id="tenant-sidebar" data-hs-layout-splitter-item='{"dynamicSize": 20, "minSize": 10}'
    class="hs-overlay hidden aydra-tenant-nav aydra-tenant-sidebar [--auto-close:lg] lg:block" aria-label="Navigation de la boutique">
    <div class="aydra-tenant-nav-inner">
        <div class="aydra-tenant-brand">
            <a href="{{ route('tenant.dashboard', absolute: false) }}" aria-label="Aydra — tableau de bord">
                <img x-show="!mini || mobile" src="{{ asset('images/brand/aydra-logo-light.svg') }}" class="h-8 w-auto dark:hidden" alt="Aydra">
                <img x-show="!mini || mobile" src="{{ asset('images/brand/aydra-logo-dark.svg') }}" class="hidden h-8 w-auto dark:block" alt="Aydra">
                <img x-show="mini && !mobile" x-cloak src="{{ asset('images/brand/aydra-mark-compact.svg') }}" class="size-8" alt="Aydra">
            </a>
        </div>
        @if ($shopName !== null)
            <div class="aydra-tenant-shop" x-show="!mini || mobile"><span>Boutique</span><strong>{{ $shopName }}</strong></div>
        @endif
        <nav class="aydra-tenant-nav-links" aria-label="Menu principal">
            {{ $navigation ?? '' }}
            @php($dashboardCurrent = request()->routeIs('tenant.dashboard'))
            <a class="aydra-tenant-link {{ $dashboardCurrent ? 'is-current' : '' }}" href="{{ route('tenant.dashboard', absolute: false) }}" title="Tableau de bord" @if($dashboardCurrent) aria-current="page" @endif><flux:icon.home class="size-5 shrink-0" /><span x-show="!mini || mobile">Tableau de bord</span></a>
            @foreach (['Catalogue' => $catalog, 'Boutique' => $shop, 'Équipe' => $team] as $heading => $items)
                @if (count($items) || ($heading === 'Boutique' && count($appearance)))
                    <div class="aydra-tenant-nav-section"><p x-show="!mini || mobile">{{ $heading }}</p>
                        @foreach ($items as [$label, $icon, $href, $current])
                            <a class="aydra-tenant-link {{ $current ? 'is-current' : '' }}" href="{{ $href }}" title="{{ $label }}" @if($current) aria-current="page" @endif><flux:icon :name="$icon" class="size-5 shrink-0" /><span x-show="!mini || mobile">{{ $label }}</span></a>
                        @endforeach
                        @if ($heading === 'Boutique' && count($appearance))
                            <details class="aydra-tenant-nav-group" @if(request()->routeIs('tenant.admin.storefront.*')) open @endif>
                                <summary class="aydra-tenant-link" title="Apparence du site">
                                    <flux:icon.swatch class="size-5 shrink-0" />
                                    <span x-show="!mini || mobile" class="grow">Apparence du site</span>
                                    <flux:icon.chevron-down x-show="!mini || mobile" class="aydra-tenant-group-chevron size-4 shrink-0" />
                                </summary>
                                <div class="aydra-tenant-group-items">
                                    @foreach ($appearance as [$label, $icon, $href, $current])
                                        <a class="aydra-tenant-link {{ $current ? 'is-current' : '' }}" href="{{ $href }}" title="{{ $label }}" @if($current) aria-current="page" @endif><flux:icon :name="$icon" class="size-5 shrink-0" /><span x-show="!mini || mobile">{{ $label }}</span></a>
                                    @endforeach
                                </div>
                            </details>
                        @endif
                    </div>
                @endif
            @endforeach
        </nav>
        <div class="aydra-tenant-nav-footer">
            <a class="aydra-tenant-link" href="{{ route('tenant.home', absolute: false) }}" title="Voir la boutique"><flux:icon.arrow-top-right-on-square class="size-5 shrink-0" /><span x-show="!mini || mobile">Voir la boutique</span></a>
        </div>
    </div>
</aside>

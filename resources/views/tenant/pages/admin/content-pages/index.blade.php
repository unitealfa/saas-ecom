@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Pages de contenu" :shop-name="$shopName">
    @if (session('status'))<div role="status" class="mb-4 rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-sm text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950 dark:text-emerald-200">{{ session('status') }}</div>@endif
    @if ($errors->any())<div role="alert" class="mb-4 rounded-lg border border-red-400 p-3 text-sm text-red-700 dark:text-red-300">{{ $errors->first() }}</div>@endif
    <section class="mx-auto grid max-w-6xl gap-6 min-w-0">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div><flux:heading size="xl">Pages de contenu</flux:heading><flux:text class="mt-1">Pages de vente indépendantes pour vos publicités. Elles ne changent pas les fiches produit ni l’apparence de la boutique.</flux:text></div>
            <div class="flex flex-wrap gap-2">
                <flux:button icon="document-text" :href="route('tenant.admin.content-pages.sales-terms', absolute: false)">Conditions de vente</flux:button>
                @if ($canManage)<flux:button variant="primary" icon="plus" :href="route('tenant.admin.content-pages.create', absolute: false)">Créer une Landing Page</flux:button>@endif
            </div>
        </header>
        <section class="grid gap-3 rounded-xl border border-zinc-200 p-4 sm:grid-cols-3 dark:border-zinc-700" aria-label="Quotas de Landing Pages">
            <div><flux:text>Pages utilisées</flux:text><flux:heading size="lg">{{ $quota['pages'] }} / {{ $quota['page_limit'] ?? 'illimité' }}</flux:heading>@if ($quota['page_limit'] !== null)<flux:text>{{ max(0, $quota['page_limit'] - $quota['pages']) }} disponible(s)</flux:text>@endif</div>
            <div><flux:text>Pages par produit</flux:text><flux:heading size="lg">{{ $quota['pages_per_product'] ?? 'illimité' }}</flux:heading></div>
            <div><flux:text>Adresses par page</flux:text><flux:heading size="lg">{{ $quota['urls_per_page'] ?? 'illimité' }}</flux:heading></div>
            <p class="text-sm text-zinc-600 dark:text-zinc-300">Les pages archivées gardent leur contenu et leurs adresses.</p>
        </section>
        <div class="grid gap-3">
            @forelse ($pages as $page)
                <article class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="min-w-0"><h2 class="font-semibold">{{ $page->title }}</h2><p class="text-sm text-zinc-600 dark:text-zinc-300">{{ $page->product?->name ?? 'Produit indisponible' }} · /pages/{{ $page->slug }}</p>
                        <div class="mt-2 flex flex-wrap items-center gap-2"><flux:badge size="sm" :color="$page->trashed() ? 'zinc' : ($page->is_published ? 'green' : 'amber')">{{ $page->trashed() ? 'Archivée' : ($page->is_published ? 'Publiée' : 'Brouillon') }}</flux:badge><flux:text>{{ 1 + $page->additional_urls_count }} adresse(s)</flux:text></div></div>
                    @if ($page->is_published && ! $page->trashed())<flux:button :href="route('tenant.storefront.landing', $page->slug, absolute: false)" target="_blank" icon="arrow-top-right-on-square">Voir</flux:button>@endif
                    @if ($canManage)<flux:button :href="route('tenant.admin.content-pages.edit', $page->uuid, absolute: false)">{{ $page->trashed() ? 'Gérer / restaurer' : 'Gérer' }}</flux:button>@endif
                </article>
            @empty
                <div class="rounded-xl border border-dashed border-zinc-300 p-8 text-center dark:border-zinc-700"><h2 class="font-semibold">Aucune Landing Page</h2><p class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">Choisissez un produit pour créer sa page publique.</p></div>
            @endforelse
        </div>
        {{ $pages->links() }}
    </section>
</x-tenant::layouts.app>

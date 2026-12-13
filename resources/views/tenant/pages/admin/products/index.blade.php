@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Produits" :shop-name="$shopName">
    <div class="mx-auto max-w-6xl space-y-6">
        <flux:heading size="xl">Produits</flux:heading>
        @if ($errors->any())<div role="alert" class="rounded-lg border border-red-400 p-4 text-red-700 dark:text-red-300">{{ $errors->first() }}</div>@endif
        @can('create', \App\Models\Tenant\Products\Product::class)
            <flux:button :href="route('tenant.admin.products.create', absolute: false)" icon="plus">Créer un produit</flux:button>
        @endcan
        <flux:table :paginate="$products">
            <flux:table.columns><flux:table.column>Produit</flux:table.column><flux:table.column>Statut</flux:table.column><flux:table.column>Actions</flux:table.column></flux:table.columns>
            <flux:table.rows>
                @forelse ($products as $product)
                    <flux:table.row :key="$product->uuid">
                        <flux:table.cell variant="strong"><a class="hover:underline" href="{{ route('tenant.admin.products.edit', $product->uuid, false) }}">{{ $product->name }}</a></flux:table.cell>
                        <flux:table.cell>{{ match($product->status) { \App\Enums\Tenant\Products\PublicationStatusEnum::DRAFT => 'Brouillon', \App\Enums\Tenant\Products\PublicationStatusEnum::PUBLISHED => 'Publié', \App\Enums\Tenant\Products\PublicationStatusEnum::ARCHIVED => 'Archivé' } }} @if($product->quota_disabled_at) · Désactivé par quota @endif</flux:table.cell>
                        <flux:table.cell><flux:dropdown position="bottom" align="end"><flux:button variant="ghost" size="sm" icon="bars-3" aria-label="Actions" /><flux:menu>@can('update', \App\Models\Tenant\Products\Product::class)<flux:menu.item :href="route('tenant.admin.products.edit', $product->uuid, false)">Modifier</flux:menu.item>@endcan
                            @can('options', \App\Models\Tenant\Products\Product::class)<flux:menu.item :href="route('tenant.admin.products.options', $product->uuid, false)">Options et valeurs</flux:menu.item>@endcan
                            @can('variants', \App\Models\Tenant\Products\Product::class)<flux:menu.item :href="route('tenant.admin.products.variants', $product->uuid, false)">Variantes et prix</flux:menu.item>@endcan
                            @can('promotions', \App\Models\Tenant\Products\Product::class)<flux:menu.item :href="route('tenant.admin.products.promotions', $product->uuid, false)">Promotions</flux:menu.item>@endcan
                            @can('reviews', \App\Models\Tenant\Products\Product::class)<flux:menu.item :href="route('tenant.admin.products.reviews', $product->uuid, false)">Avis</flux:menu.item>@endcan
                            @can('images', \App\Models\Tenant\Products\Product::class)<flux:menu.item :href="route('tenant.admin.products.edit', $product->uuid, false).'#images'">Images</flux:menu.item>@endcan
                            @can('publish', \App\Models\Tenant\Products\Product::class)
                                @if ($product->status !== \App\Enums\Tenant\Products\PublicationStatusEnum::ARCHIVED)
                                    <form method="POST" action="{{ route('tenant.admin.products.publication', $product->uuid, false) }}">
                                        @csrf @method('PATCH')
                                        <input type="hidden" name="expected_state" value="{{ app(\App\Services\Tenant\Products\ProductEditor::class)->state($product) }}">
                                        <input type="hidden" name="action" value="{{ $product->status === \App\Enums\Tenant\Products\PublicationStatusEnum::DRAFT ? 'publish' : 'unpublish' }}">
                                        <flux:menu.item as="button" type="submit">{{ $product->status === \App\Enums\Tenant\Products\PublicationStatusEnum::DRAFT ? 'Publier' : 'Retirer de la vente' }}</flux:menu.item>
                                    </form>
                                @endif
                            @endcan
                        </flux:menu></flux:dropdown></flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row><flux:table.cell colspan="3">Aucun produit trouvé.</flux:table.cell></flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>
</x-tenant::layouts.app>

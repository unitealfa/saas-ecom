@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Catégories" :shop-name="$shopName">
    <div class="mx-auto max-w-6xl space-y-6">
        <div>
            <flux:heading size="xl">Catégories</flux:heading>
            <flux:text>Consultez les catégories de votre boutique.</flux:text>
            @can('create', \App\Models\Tenant\Catalog\Category::class)
                <flux:button :href="route('tenant.admin.categories.create', absolute: false)" icon="plus" class="mt-4">Créer une catégorie</flux:button>
            @endcan
            @can('create', \App\Models\Tenant\Catalog\Tag::class)
                <flux:button :href="route('tenant.admin.tags.create', absolute: false)" icon="tag" class="mt-4">Créer une étiquette</flux:button>
            @endcan
        </div>
        <form method="GET" class="flex flex-wrap items-end gap-3">
            <flux:input name="search" label="Rechercher" :value="$search" placeholder="Nom de catégorie" class="max-w-sm" />
            <flux:button type="submit" icon="magnifying-glass">Rechercher</flux:button>
        </form>
        <flux:table :paginate="$categories">
            <flux:table.columns>
                <flux:table.column>Catégorie</flux:table.column>
                <flux:table.column>Catégorie parente</flux:table.column>
                <flux:table.column>Ordre</flux:table.column>
                <flux:table.column>Statut</flux:table.column>
                <flux:table.column>Actions</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @forelse ($categories as $category)
                    <flux:table.row :key="$category->uuid">
                        <flux:table.cell variant="strong">{{ $category->name }}</flux:table.cell>
                        <flux:table.cell>{{ $category->parent?->name ?? '—' }}</flux:table.cell>
                        <flux:table.cell>{{ $category->position }}</flux:table.cell>
                        <flux:table.cell><flux:badge size="sm" :color="$category->is_active ? 'green' : 'zinc'">{{ $category->is_active ? 'Active' : 'Inactive' }}</flux:badge></flux:table.cell>
                        <flux:table.cell>
                            @if (auth('tenant')->user()->can('update', \App\Models\Tenant\Catalog\Category::class) || auth('tenant')->user()->can('create', \App\Models\Tenant\Catalog\Category::class))
                                <flux:dropdown position="bottom" align="end"><flux:button variant="ghost" size="sm" icon="bars-3" aria-label="Actions" /><flux:menu>
                                    @can('update', \App\Models\Tenant\Catalog\Category::class)<flux:menu.item :href="route('tenant.admin.categories.edit', $category->uuid, false)">Modifier et déplacer</flux:menu.item>@endcan
                                    @can('create', \App\Models\Tenant\Catalog\Category::class)<flux:menu.item :href="route('tenant.admin.categories.create', ['parent' => $category->uuid], false)">Créer une sous-catégorie</flux:menu.item>@endcan
                                </flux:menu></flux:dropdown>
                            @endif
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row><flux:table.cell colspan="5">Aucune catégorie trouvée.</flux:table.cell></flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>
</x-tenant::layouts.app>

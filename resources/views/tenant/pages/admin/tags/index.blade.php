@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Étiquettes" :shop-name="$shopName">
    <div class="mx-auto max-w-6xl space-y-6">
        <flux:heading size="xl">Étiquettes produit</flux:heading>
        @can('create', \App\Models\Tenant\Catalog\Tag::class)
            <flux:button :href="route('tenant.admin.tags.create', absolute: false)" icon="plus">Créer une étiquette</flux:button>
        @endcan
        <form method="GET" class="flex flex-wrap items-end gap-3">
            <flux:input name="search" label="Rechercher une étiquette" :value="$search" placeholder="Nom de l’étiquette" class="max-w-sm" />
            <flux:button type="submit" icon="magnifying-glass">Rechercher</flux:button>
            @if ($search !== '')<flux:button :href="route('tenant.admin.tags.index', absolute: false)">Effacer</flux:button>@endif
        </form>
        <flux:table :paginate="$tags">
            <flux:table.columns><flux:table.column>Nom</flux:table.column><flux:table.column>Slug</flux:table.column><flux:table.column>Statut</flux:table.column><flux:table.column>Actions</flux:table.column></flux:table.columns>
            <flux:table.rows>
                @forelse ($tags as $tag)
                    <flux:table.row :key="$tag->uuid">
                        <flux:table.cell variant="strong">{{ $tag->name }}</flux:table.cell>
                        <flux:table.cell>{{ $tag->slug }}</flux:table.cell>
                        <flux:table.cell>{{ $tag->is_active ? 'Active' : 'Inactive' }}</flux:table.cell>
                        <flux:table.cell><flux:dropdown position="bottom" align="end"><flux:button variant="ghost" size="sm" icon="bars-3" aria-label="Actions" /><flux:menu><flux:menu.item :href="route('tenant.admin.tags.edit', $tag->uuid, false)">Modifier</flux:menu.item></flux:menu></flux:dropdown></flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row><flux:table.cell colspan="4">Aucune étiquette trouvée.</flux:table.cell></flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </div>
</x-tenant::layouts.app>

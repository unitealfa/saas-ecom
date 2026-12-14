@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Stock" :shop-name="$shopName">
    <div class="mx-auto max-w-6xl space-y-6">
        <div><flux:heading size="xl">Stock</flux:heading><flux:text>Consultez les quantités de chaque variante et leurs mouvements.</flux:text></div>
        <form method="GET" class="flex flex-wrap items-end gap-3"><flux:input name="search" label="Rechercher" :value="$search" placeholder="Produit ou SKU" /><flux:button type="submit" icon="magnifying-glass">Rechercher</flux:button></form>
        <flux:table :paginate="$variants"><flux:table.columns><flux:table.column>Produit</flux:table.column><flux:table.column>Variante / SKU</flux:table.column><flux:table.column>Physique</flux:table.column><flux:table.column>Réservé</flux:table.column><flux:table.column>Quarantaine</flux:table.column><flux:table.column>Disponible</flux:table.column><flux:table.column>Actions</flux:table.column></flux:table.columns><flux:table.rows>
            @forelse ($variants as $variant)<flux:table.row :key="$variant->uuid"><flux:table.cell variant="strong">{{ $variant->product->name }}</flux:table.cell><flux:table.cell>{{ $variant->label }} · {{ $variant->sku }}</flux:table.cell><flux:table.cell>{{ $variant->physical_stock }}</flux:table.cell><flux:table.cell>{{ $variant->reserved_stock }}</flux:table.cell><flux:table.cell>{{ $variant->quarantine_stock }}</flux:table.cell><flux:table.cell>{{ $variant->physical_stock - $variant->reserved_stock }}</flux:table.cell><flux:table.cell><flux:button size="sm" :href="route('tenant.admin.stock.show', $variant->uuid, false)">Consulter</flux:button></flux:table.cell></flux:table.row>
            @empty <flux:table.row><flux:table.cell colspan="7">Aucune variante trouvée.</flux:table.cell></flux:table.row> @endforelse
        </flux:table.rows></flux:table>
    </div>
</x-tenant::layouts.app>

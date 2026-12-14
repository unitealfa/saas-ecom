@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Variantes et prix" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-6">
        <div><flux:heading size="xl">Variantes et prix</flux:heading><flux:text>{{ $product->name }}</flux:text></div>
        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-red-400 p-4 text-red-700 dark:text-red-300">{{ $errors->first() }}</div>
        @endif
        @forelse ($variants as $variant)
            <form method="POST" action="{{ route('tenant.admin.products.variants.update', [$product->uuid, $variant->uuid], false) }}" class="space-y-4 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">
                @csrf @method('PUT')
                <input type="hidden" name="expected_state" value="{{ $editor->state($variant) }}">
                <div><flux:heading>{{ $variant->label }}</flux:heading><flux:text>SKU : {{ $variant->sku }} · {{ $variant->is_active ? 'Active' : 'Inactive' }}</flux:text>
                    @can('viewAny', \App\Models\Tenant\Products\ProductVariant::class)<a class="text-sm text-indigo-700 underline dark:text-indigo-300" href="{{ route('tenant.admin.stock.show', $variant->uuid, false) }}">Voir le stock et ses mouvements</a>@endcan
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input name="sale_price" label="Prix de vente *" type="number" min="0" step="0.01" :value="$variant->sale_price" required />
                    <flux:input name="unit_cost" label="Coût unitaire *" type="number" min="0" step="0.01" :value="$variant->unit_cost" required />
                </div>
                <flux:button type="submit" variant="primary">Enregistrer</flux:button>
            </form>
        @empty
            <flux:text>Aucune variante disponible.</flux:text>
        @endforelse
        <flux:button :href="route('tenant.admin.products.edit', $product->uuid, false)">Retour au produit</flux:button>
    </div>
</x-tenant::layouts.app>

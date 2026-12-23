@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Variantes et prix" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-6">
        <div class="space-y-1"><flux:heading size="xl">Variantes du produit</flux:heading><flux:text>{{ $product->name }} · modifiez ici les SKU, prix et disponibilités. Le stock et les images restent gérés dans leurs écrans dédiés.</flux:text></div>
        @if ($errors->any())
            <div role="alert" class="rounded-lg border border-red-400 p-4 text-red-700 dark:text-red-300">{{ $errors->first() }}</div>
        @endif
        @forelse ($variants as $variant)
            <form method="POST" action="{{ route('tenant.admin.products.variants.update', [$product->uuid, $variant->uuid], false) }}" class="space-y-4 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">
                @csrf @method('PUT')
                <input type="hidden" name="expected_state" value="{{ $editor->state($variant) }}">
                <input type="hidden" name="is_active" value="0">
                <div class="space-y-2"><flux:heading>{{ $variant->label }}</flux:heading><flux:text>{{ $variant->is_active ? 'Proposée au public' : 'Masquée au public' }}{{ $variant->used_at ? ' · Déjà utilisée' : '' }}</flux:text>
                    @can('viewAny', \App\Models\Tenant\Products\ProductVariant::class)<a class="text-sm text-indigo-700 underline dark:text-indigo-300" href="{{ route('tenant.admin.stock.show', $variant->uuid, false) }}">Voir le stock et ses mouvements</a>@endcan
                    <div class="flex flex-wrap gap-x-4 gap-y-2 text-sm">
                        @can('images', \App\Models\Tenant\Products\Product::class)<a class="text-indigo-700 underline dark:text-indigo-300" href="{{ route('tenant.admin.products.edit', $product->uuid, false) }}#images">Gérer les images</a>@endcan
                        @can('promotions', \App\Models\Tenant\Products\Product::class)<a class="text-indigo-700 underline dark:text-indigo-300" href="{{ route('tenant.admin.products.promotions', $product->uuid, false) }}">Gérer les promotions</a>@endcan
                    </div>
                </div>
                <div class="grid gap-4 sm:grid-cols-3">
                    <flux:input name="sku" label="Référence SKU *" :value="$variant->sku" required maxlength="255" :readonly="$variant->used_at !== null" />
                    <flux:input name="sale_price" label="Prix de vente *" type="number" min="0" step="0.01" :value="$variant->sale_price" required />
                    <flux:input name="unit_cost" label="Coût unitaire *" type="number" min="0" step="0.01" :value="$variant->unit_cost" required />
                </div>
                @if ($variant->used_at)<flux:text>Le SKU d’une variante déjà utilisée reste immuable pour préserver l’historique de vente.</flux:text>@endif
                <label class="flex items-center gap-2"><input type="checkbox" name="is_active" value="1" @checked($variant->is_active)> Variante disponible à la vente</label>
                <flux:button type="submit" variant="primary">Enregistrer</flux:button>
            </form>
        @empty
            <flux:text>Aucune variante disponible.</flux:text>
        @endforelse
        <flux:button :href="route('tenant.admin.products.edit', $product->uuid, false)">Retour au produit</flux:button>
    </div>
</x-tenant::layouts.app>

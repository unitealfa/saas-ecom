@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Images du produit" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-6">
        <div><flux:heading size="xl">Images du produit</flux:heading><flux:text>{{ $product->name }}</flux:text></div>
        @if ($errors->any())<div role="alert" class="rounded-lg border border-red-400 p-4 text-red-700 dark:text-red-300">{{ $errors->first() }}</div>@endif
        <form method="POST" enctype="multipart/form-data" action="{{ route('tenant.admin.products.images.store', $product->uuid, false) }}" class="space-y-4 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">
            @csrf
            <flux:input type="file" name="image" label="Image *" accept="image/jpeg,image/png,image/webp" required description="JPEG, PNG ou WebP, 5 Mo maximum." />
            <div x-data="{ value: '', label: 'Produit' }">
                <label class="mb-2 block text-sm font-medium">Associer à</label>
                <input type="hidden" name="variant_uuid" :value="value">
                <flux:dropdown><flux:button type="button" icon:trailing="chevron-down"><span x-text="label"></span></flux:button><flux:menu>
                    <flux:menu.item type="button" @click="value = ''; label = 'Produit'">Produit</flux:menu.item>
                    @foreach ($variants as $variant)<flux:menu.item type="button" data-value="{{ $variant->uuid }}" @click="value = $el.dataset.value; label = $el.textContent.trim()">{{ $variant->label }} · {{ $variant->sku }}</flux:menu.item>@endforeach
                </flux:menu></flux:dropdown>
            </div>
            <flux:input name="alt_text" label="Texte alternatif" :value="old('alt_text')" />
            <label class="flex items-center gap-2"><input type="checkbox" name="is_primary" value="1"> Définir comme image principale</label>
            <flux:button type="submit" variant="primary">Ajouter l’image</flux:button>
        </form>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @forelse ($images as $image)
                <div class="space-y-2 rounded-xl border border-indigo-200 p-3 dark:border-indigo-800">
                    <img class="aspect-square w-full rounded-lg object-cover" src="{{ route('tenant.admin.products.images.show', [$product->uuid, $image->uuid], false) }}" alt="{{ $image->alt_text }}">
                    <flux:text>{{ $image->model_type === $product->getMorphClass() ? 'Produit' : ($variants->firstWhere('id', $image->model_id)?->label ?? 'Variante') }}{{ $image->is_primary ? ' · Principale' : '' }}</flux:text>
                </div>
            @empty <flux:text>Aucune image ajoutée.</flux:text> @endforelse
        </div>
        <flux:button :href="route('tenant.admin.products.index', absolute: false)">Retour aux produits</flux:button>
    </div>
</x-tenant::layouts.app>

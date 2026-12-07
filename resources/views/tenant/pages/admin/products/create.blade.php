@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Créer un produit physique" :shop-name="$shopName">
    <div class="mx-auto max-w-3xl space-y-6">
        <flux:heading size="xl">Créer un produit physique</flux:heading>
        <flux:text>Le produit sera enregistré en brouillon avec un stock initial de zéro.</flux:text>
        <form method="POST" action="{{ route('tenant.admin.products.store', absolute: false) }}" class="space-y-5">
            @csrf
            <flux:error name="quota" />
            <flux:input name="name" label="Nom *" :value="old('name')" required maxlength="255" />
            <flux:input name="slug" label="Adresse *" :value="old('slug')" required maxlength="255" description="Lettres minuscules, chiffres et tirets." />
            @php($selectedCategory = collect($categories)->firstWhere('uuid', old('category_uuid')))
            @if (count($categories) === 0)
                <flux:callout variant="warning">
                    Aucune catégorie n’est disponible dans cette boutique. Une catégorie est nécessaire pour créer un produit.
                    @can('create', \App\Models\Tenant\Catalog\Category::class)
                        <a href="{{ route('tenant.admin.categories.create', absolute: false) }}" class="underline">Créer une catégorie</a>
                    @endcan
                </flux:callout>
            @endif
            <div x-data="{ value: $el.dataset.value, label: $el.dataset.label }" data-value="{{ old('category_uuid', '') }}" data-label="{{ $selectedCategory['name'] ?? 'Choisir une catégorie' }}">
                <label id="category-label" class="mb-2 block text-sm font-medium">Catégorie *</label>
                <input type="hidden" name="category_uuid" :value="value" value="{{ old('category_uuid', '') }}">
                <flux:dropdown><flux:button type="button" icon:trailing="chevron-down" class="w-full justify-between" aria-labelledby="category-label category-value"><span id="category-value" x-text="label">{{ $selectedCategory['name'] ?? 'Choisir une catégorie' }}</span></flux:button>
                    <flux:menu>
                        @foreach ($categories as $category)
                            <flux:menu.item type="button" data-value="{{ $category['uuid'] }}" @click="value = $el.dataset.value; label = $el.textContent.trim()">{{ $category['name'] }} ({{ $category['slug'] }})</flux:menu.item>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>
            </div>
            <flux:error name="category_uuid" />
            <flux:textarea name="description" label="Description">{{ old('description') }}</flux:textarea>
            <div class="space-y-3 rounded-xl border border-indigo-200 p-4 dark:border-indigo-800">
                <flux:heading>Personnalisation</flux:heading>
                <input type="hidden" name="allows_customization" value="0">
                <flux:checkbox name="allows_customization" value="1" label="Autoriser un texte libre" :checked="(bool) old('allows_customization', false)" />
                <flux:textarea name="customization_instructions" label="Instructions pour le client" description="Facultatif. Par exemple : Écrivez le prénom à imprimer.">{{ old('customization_instructions') }}</flux:textarea>
            </div>
            <flux:input name="sale_unit" label="Unité de vente *" :value="old('sale_unit', 'pièce')" required maxlength="255" />
            <flux:input name="sku" label="Référence SKU *" :value="old('sku')" required maxlength="255" />
            <flux:input type="number" name="sale_price" label="Prix de vente *" :value="old('sale_price')" min="0" step="0.01" required />
            <flux:input type="number" name="unit_cost" label="Coût unitaire *" :value="old('unit_cost')" min="0" step="0.01" required />
            <flux:button type="submit" variant="primary">Créer le produit</flux:button>
        </form>
    </div>
</x-tenant::layouts.app>

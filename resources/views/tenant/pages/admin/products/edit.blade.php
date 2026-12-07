@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Modifier le produit" :shop-name="$shopName">
    <div class="mx-auto max-w-3xl space-y-6">
        <flux:heading size="xl">Modifier le produit</flux:heading>
        <form method="POST" action="{{ route('tenant.admin.products.update', $product->uuid, false) }}" class="space-y-5">
            @csrf @method('PUT')
            <input type="hidden" name="expected_state" value="{{ old('expected_state', $expectedState) }}">
            <flux:error name="expected_state" />
            <flux:input name="name" label="Nom *" :value="old('name', $product->name)" required maxlength="255" />
            <flux:input name="slug" label="Adresse *" :value="old('slug', $product->slug)" required maxlength="255" description="Lettres minuscules, chiffres et tirets." />
            @php($selected = old('category_uuid', $currentCategory?->uuid ?? ''))
            @php($selectedCategory = collect($categories)->firstWhere('uuid', $selected))
            <div x-data="{ value: $el.dataset.value, label: $el.dataset.label }" data-value="{{ $selected }}" data-label="{{ $selectedCategory['name'] ?? 'Choisir une catégorie' }}">
                <label id="category-label" class="mb-2 block text-sm font-medium">Catégorie *</label>
                <input type="hidden" name="category_uuid" :value="value" value="{{ $selected }}">
                <flux:dropdown><flux:button type="button" icon:trailing="chevron-down" class="w-full justify-between" aria-labelledby="category-label category-value"><span id="category-value" x-text="label">{{ $selectedCategory['name'] ?? 'Choisir une catégorie' }}</span></flux:button>
                    <flux:menu>@foreach ($categories as $category)<flux:menu.item type="button" data-value="{{ $category['uuid'] }}" @click="value = $el.dataset.value; label = $el.textContent.trim()">{{ $category['name'] }} ({{ $category['slug'] }})</flux:menu.item>@endforeach</flux:menu>
                </flux:dropdown>
            </div>
            <flux:error name="category_uuid" />
            <flux:input name="brand" label="Marque" :value="old('brand', $product->brand)" maxlength="255" />
            <flux:textarea name="short_description" label="Description courte">{{ old('short_description', $product->short_description) }}</flux:textarea>
            <flux:textarea name="description" label="Description">{{ old('description', $product->description) }}</flux:textarea>
            <div class="space-y-3 rounded-xl border border-indigo-200 p-4 dark:border-indigo-800">
                <flux:heading>Personnalisation</flux:heading>
                <input type="hidden" name="allows_customization" value="0">
                <flux:checkbox name="allows_customization" value="1" label="Autoriser un texte libre" :checked="(bool) old('allows_customization', $product->allows_customization)" />
                <flux:textarea name="customization_instructions" label="Instructions pour le client" description="Facultatif. Par exemple : Écrivez le prénom à imprimer.">{{ old('customization_instructions', $product->customization_instructions) }}</flux:textarea>
            </div>
            <flux:input name="sale_unit" label="Unité de vente *" :value="old('sale_unit', $product->sale_unit)" required maxlength="255" />
            <div class="flex flex-wrap gap-3"><flux:button type="submit" variant="primary">Enregistrer</flux:button><flux:button :href="route('tenant.admin.products.index', absolute: false)">Annuler</flux:button></div>
        </form>
    </div>
</x-tenant::layouts.app>

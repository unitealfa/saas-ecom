@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Fiche produit" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div><flux:text>Produit</flux:text><flux:heading size="xl">{{ $product->name }}</flux:heading><flux:text>{{ match($product->status) { \App\Enums\Tenant\Products\PublicationStatusEnum::DRAFT => 'Brouillon', \App\Enums\Tenant\Products\PublicationStatusEnum::PUBLISHED => 'Publié', \App\Enums\Tenant\Products\PublicationStatusEnum::ARCHIVED => 'Archivé' } }} @if($product->quota_disabled_at) · Désactivé par quota @endif</flux:text></div>
            <div class="flex flex-wrap gap-2">
                @can('options', \App\Models\Tenant\Products\Product::class)<flux:button :href="route('tenant.admin.products.options', $product->uuid, false)">Options</flux:button>@endcan
                @can('variants', \App\Models\Tenant\Products\Product::class)<flux:button :href="route('tenant.admin.products.variants', $product->uuid, false)">Variantes et prix</flux:button>@endcan
                @can('promotions', \App\Models\Tenant\Products\Product::class)<flux:button :href="route('tenant.admin.products.promotions', $product->uuid, false)">Promotions</flux:button>@endcan
                @can('reviews', \App\Models\Tenant\Products\Product::class)<flux:button :href="route('tenant.admin.products.reviews', $product->uuid, false)">Avis</flux:button>@endcan
                @can('publish', \App\Models\Tenant\Products\Product::class)
                    @if ($product->status !== \App\Enums\Tenant\Products\PublicationStatusEnum::ARCHIVED)
                        <form method="POST" action="{{ route('tenant.admin.products.publication', $product->uuid, false) }}">@csrf @method('PATCH')
                            <input type="hidden" name="expected_state" value="{{ $expectedState }}">
                            <input type="hidden" name="action" value="{{ $product->status === \App\Enums\Tenant\Products\PublicationStatusEnum::DRAFT ? 'publish' : 'unpublish' }}">
                            <flux:button type="submit" variant="primary">{{ $product->status === \App\Enums\Tenant\Products\PublicationStatusEnum::DRAFT ? 'Publier' : 'Retirer de la vente' }}</flux:button>
                        </form>
                    @endif
                @endcan
            </div>
        </div>
        @if ($errors->any())<div role="alert" class="rounded-lg border border-red-400 p-4 text-red-700 dark:text-red-300">{{ $errors->first() }}</div>@endif
        @can('update', \App\Models\Tenant\Products\Product::class)
        <section class="space-y-4 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">
        <flux:heading size="lg">Informations du produit</flux:heading>
        <form method="POST" action="{{ route('tenant.admin.products.update', $product->uuid, false) }}" class="space-y-5">
            @csrf @method('PUT')
            <input type="hidden" name="expected_state" value="{{ old('expected_state', $expectedState) }}">
            <flux:error name="expected_state" />
            <flux:input name="name" label="Nom *" :value="old('name', $product->name)" required maxlength="255" />
            <flux:input name="slug" label="Slug *" :value="old('slug', $product->slug)" required maxlength="255" description="Lettres minuscules, chiffres et tirets." />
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
        </section>
        @endcan
        @can('images', \App\Models\Tenant\Products\Product::class)
        <section id="images" class="space-y-4 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">
            <div><flux:heading size="lg">Images</flux:heading><flux:text>Ajoutez une image au produit ou à une variante.</flux:text></div>
            <form method="POST" enctype="multipart/form-data" action="{{ route('tenant.admin.products.images.store', $product->uuid, false) }}" class="space-y-4">
                @csrf
                <flux:input type="file" name="image" label="Image *" accept="image/jpeg,image/png,image/webp" required description="JPEG, PNG ou WebP, 5 Mo maximum." />
                <div x-data="{ value: '', label: 'Produit' }"><label class="mb-2 block text-sm font-medium">Associer à</label><input type="hidden" name="variant_uuid" :value="value">
                    <flux:dropdown><flux:button type="button" icon:trailing="chevron-down"><span x-text="label"></span></flux:button><flux:menu>
                        <flux:menu.item type="button" @click="value = ''; label = 'Produit'">Produit</flux:menu.item>
                        @foreach ($variants as $variant)<flux:menu.item type="button" data-value="{{ $variant->uuid }}" @click="value = $el.dataset.value; label = $el.textContent.trim()">{{ $variant->label }} · {{ $variant->sku }}</flux:menu.item>@endforeach
                    </flux:menu></flux:dropdown>
                </div>
                <flux:input name="alt_text" label="Texte alternatif" :value="old('alt_text')" />
                <flux:checkbox name="is_primary" value="1" label="Définir comme image principale" />
                <flux:button type="submit">Ajouter l’image</flux:button>
            </form>
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @forelse ($images as $image)
                    <div class="space-y-2 rounded-lg border border-indigo-200 p-3 dark:border-indigo-800">
                        <img class="aspect-square w-full rounded-lg object-cover" src="{{ route('tenant.admin.products.images.show', [$product->uuid, $image->uuid], false) }}" alt="{{ $image->alt_text }}">
                        <flux:text>{{ $image->model_type === $product->getMorphClass() ? 'Produit' : ($variants->firstWhere('id', $image->model_id)?->label ?? 'Variante') }}{{ $image->is_primary ? ' · Principale' : '' }}</flux:text>
                    </div>
                @empty <flux:text>Aucune image ajoutée.</flux:text> @endforelse
            </div>
        </section>
        @endcan
        <flux:button :href="route('tenant.admin.products.index', absolute: false)">Retour aux produits</flux:button>
    </div>
</x-tenant::layouts.app>

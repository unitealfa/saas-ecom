@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app :title="$category ? 'Modifier la catégorie' : 'Créer une catégorie'" :shop-name="$shopName">
    <div class="mx-auto max-w-3xl space-y-6">
        <div>
            <flux:heading size="xl">{{ $category ? 'Modifier la catégorie' : 'Créer une catégorie' }}</flux:heading>
            <flux:text>Choisissez une catégorie parente pour créer une sous-catégorie.</flux:text>
        </div>
        <form method="POST" action="{{ $category ? route('tenant.admin.categories.update', $category->uuid, false) : route('tenant.admin.categories.store', absolute: false) }}" class="space-y-5">
            @csrf
            @if ($category)
                @method('PUT')
                <input type="hidden" name="expected_state" value="{{ old('expected_state', $expectedState) }}">
                <flux:error name="expected_state" />
            @endif
            <flux:input name="name" label="Nom " :value="old('name', $category?->name)" required maxlength="255" />
            <flux:input name="slug" label="Slug " :value="old('slug', $category?->slug)" required maxlength="255" description="Lettres minuscules, chiffres et tirets." />
            @php($parentUuid = old('parent_uuid', $category?->parent?->uuid ?? ($initialParent ?? '')))
            @php($selectedParent = collect($parents)->firstWhere('uuid', $parentUuid))
            <div x-data="{ value: $el.dataset.value, label: $el.dataset.label }" data-value="{{ $parentUuid }}" data-label="{{ $selectedParent['name'] ?? 'Aucune, catégorie principale' }}">
                <label id="parent-label" class="mb-2 block text-sm font-medium">Catégorie parente</label>
                <input type="hidden" name="parent_uuid" :value="value" value="{{ $parentUuid }}">
                <flux:dropdown>
                    <flux:button type="button" icon:trailing="chevron-down" class="w-full justify-between" aria-labelledby="parent-label parent-value"><span id="parent-value" x-text="label">{{ $selectedParent['name'] ?? 'Aucune, catégorie principale' }}</span></flux:button>
                    <flux:menu>
                        <flux:menu.item type="button" data-value="" @click="value = $el.dataset.value; label = $el.textContent.trim()">Aucune, catégorie principale</flux:menu.item>
                        @foreach ($parents as $parent)
                            @if ($category && $parent['uuid'] === $category->uuid) @continue @endif
                            <flux:menu.item type="button" data-value="{{ $parent['uuid'] }}" @click="value = $el.dataset.value; label = $el.textContent.trim()">{{ $parent['name'] }} ({{ $parent['slug'] }})</flux:menu.item>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>
                <flux:error name="parent_uuid" />
            </div>
            <flux:textarea name="description" label="Description" maxlength="8000">{{ old('description', $category?->description) }}</flux:textarea>
            @if ($category)
                <flux:input type="number" name="position" label="Ordre d’affichage " :value="old('position', $category->position)" description="Les valeurs les plus petites apparaissent en premier." required min="-2147483648" max="2147483647" />
                <input type="hidden" name="is_active" value="0">
                <flux:checkbox name="is_active" value="1" label="Catégorie active" :checked="(bool) old('is_active', $category->is_active)" />
            @endif
            <div class="flex flex-wrap gap-3">
                <flux:button type="submit" variant="primary">{{ $category ? 'Enregistrer les modifications' : 'Créer la catégorie' }}</flux:button>
                <flux:button :href="route('tenant.admin.categories.index', absolute: false)">Annuler</flux:button>
            </div>
        </form>
    </div>
</x-tenant::layouts.app>

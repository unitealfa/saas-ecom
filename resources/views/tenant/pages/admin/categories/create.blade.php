@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Créer une catégorie" :shop-name="$shopName">
    <div class="mx-auto max-w-3xl space-y-6">
        <div>
            <flux:heading size="xl">Créer une catégorie</flux:heading>
            <flux:text>Choisissez une catégorie parente pour créer une sous-catégorie.</flux:text>
        </div>
        <form method="POST" action="{{ route('tenant.admin.categories.store', absolute: false) }}" class="space-y-5">
            @csrf
            <flux:input name="name" label="Nom *" :value="old('name')" required maxlength="255" />
            <flux:input name="slug" label="Adresse *" :value="old('slug')" required maxlength="255" description="Lettres minuscules, chiffres et tirets." />
            @php($selectedParent = collect($parents)->firstWhere('uuid', old('parent_uuid')))
            <div x-data="{ value: $el.dataset.value, label: $el.dataset.label }" data-value="{{ old('parent_uuid', '') }}" data-label="{{ $selectedParent['name'] ?? 'Aucune, catégorie principale' }}">
                <label id="parent-label" class="mb-2 block text-sm font-medium">Catégorie parente</label>
                <input type="hidden" name="parent_uuid" :value="value" value="{{ old('parent_uuid', '') }}">
                <flux:dropdown>
                    <flux:button type="button" icon:trailing="chevron-down" class="w-full justify-between" aria-labelledby="parent-label parent-value"><span id="parent-value" x-text="label">{{ $selectedParent['name'] ?? 'Aucune, catégorie principale' }}</span></flux:button>
                    <flux:menu>
                        <flux:menu.item type="button" data-value="" @click="value = $el.dataset.value; label = $el.textContent.trim()">Aucune, catégorie principale</flux:menu.item>
                        @foreach ($parents as $parent)
                            <flux:menu.item type="button" data-value="{{ $parent['uuid'] }}" @click="value = $el.dataset.value; label = $el.textContent.trim()">{{ $parent['name'] }} ({{ $parent['slug'] }})</flux:menu.item>
                        @endforeach
                    </flux:menu>
                </flux:dropdown>
                <flux:error name="parent_uuid" />
            </div>
            <flux:textarea name="description" label="Description" maxlength="8000">{{ old('description') }}</flux:textarea>
            <div class="flex flex-wrap gap-3">
                <flux:button type="submit" variant="primary">Créer la catégorie</flux:button>
                <flux:button :href="route('tenant.admin.categories.index', absolute: false)">Annuler</flux:button>
            </div>
        </form>
    </div>
</x-tenant::layouts.app>

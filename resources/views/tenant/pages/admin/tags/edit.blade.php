@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Modifier une étiquette" :shop-name="$shopName">
    <div class="mx-auto max-w-3xl space-y-6">
        <flux:heading size="xl">Modifier l’étiquette</flux:heading>
        <form method="POST" action="{{ route('tenant.admin.tags.update', $tag->uuid, false) }}" class="space-y-5">
            @csrf @method('PUT')
            <input type="hidden" name="expected_state" value="{{ old('expected_state', $expectedState) }}">
            <flux:error name="expected_state" />
            <flux:input name="name" label="Nom *" :value="old('name', $tag->name)" required maxlength="255" />
            <flux:input name="slug" label="Adresse *" :value="old('slug', $tag->slug)" required maxlength="255" />
            <flux:textarea name="description" label="Description" maxlength="8000">{{ old('description', $tag->description) }}</flux:textarea>
            <input type="hidden" name="is_active" value="0">
            <flux:checkbox name="is_active" value="1" label="Étiquette active" :checked="(bool) old('is_active', $tag->is_active)" />
            <div class="flex flex-wrap gap-3"><flux:button type="submit" variant="primary">Enregistrer</flux:button><flux:button :href="route('tenant.admin.tags.index', absolute: false)">Annuler</flux:button></div>
        </form>
    </div>
</x-tenant::layouts.app>

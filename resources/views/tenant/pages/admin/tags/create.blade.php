@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Créer une étiquette" :shop-name="$shopName">
    <div class="mx-auto max-w-3xl space-y-6">
        <div>
            <flux:heading size="xl">Créer une étiquette produit</flux:heading>
            <flux:text>Les étiquettes permettent de regrouper des produits autour d’un thème.</flux:text>
        </div>
        <form method="POST" action="{{ route('tenant.admin.tags.store', absolute: false) }}" class="space-y-5">
            @csrf
            <flux:input name="name" label="Nom *" :value="old('name')" required maxlength="255" />
            <flux:input name="slug" label="Adresse *" :value="old('slug')" required maxlength="255" description="Lettres minuscules, chiffres et tirets." />
            <flux:textarea name="description" label="Description" maxlength="8000">{{ old('description') }}</flux:textarea>
            <div class="flex flex-wrap gap-3">
                <flux:button type="submit" variant="primary">Créer l’étiquette</flux:button>
                <flux:button :href="route('tenant.dashboard', absolute: false)">Retour au tableau de bord</flux:button>
            </div>
        </form>
    </div>
</x-tenant::layouts.app>

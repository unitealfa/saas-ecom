@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Promotions" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-6">
        <div><flux:heading size="xl">Promotions</flux:heading><flux:text>{{ $product->name }}</flux:text></div>
        @if ($errors->any())<flux:callout variant="danger">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</flux:callout>@endif
        <form method="POST" action="{{ route('tenant.admin.products.promotions.store', $product->uuid, false) }}" class="space-y-4 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">
            @csrf
            <flux:heading size="lg">Nouvelle promotion</flux:heading>
            <flux:input name="name" label="Nom *" :value="old('name')" required maxlength="255" />
            <div x-data="{ value: @js(old('variant_uuid', '')), label: 'Tout le produit' }"><label class="mb-2 block text-sm font-medium">Appliquer à</label><input type="hidden" name="variant_uuid" :value="value">
                <flux:dropdown><flux:button type="button" icon:trailing="chevron-down"><span x-text="label"></span></flux:button><flux:menu>
                    <flux:menu.item type="button" @click="value = ''; label = 'Tout le produit'">Tout le produit</flux:menu.item>
                    @foreach ($variants as $variant)<flux:menu.item type="button" data-value="{{ $variant->uuid }}" @click="value = $el.dataset.value; label = $el.textContent.trim()">{{ $variant->label }} · {{ $variant->sku }}</flux:menu.item>@endforeach
                </flux:menu></flux:dropdown>
            </div>
            <div x-data="{ value: @js((string) old('discount_type', '1')), labels: {'1':'Pourcentage', '2':'Montant déduit par unité', '3':'Prix unitaire fixe'} }"><label class="mb-2 block text-sm font-medium">Type de réduction *</label><input type="hidden" name="discount_type" :value="value">
                <flux:dropdown><flux:button type="button" icon:trailing="chevron-down"><span x-text="labels[value]"></span></flux:button><flux:menu>@foreach ([1=>'Pourcentage', 2=>'Montant déduit par unité', 3=>'Prix unitaire fixe'] as $code=>$label)<flux:menu.item type="button" @click="value = '{{ $code }}'">{{ $label }}</flux:menu.item>@endforeach</flux:menu></flux:dropdown>
            </div>
            <div class="grid gap-4 sm:grid-cols-3"><flux:input type="number" name="value" label="Valeur *" :value="old('value')" min="0" step="0.01" required /><flux:input type="number" name="minimum_quantity" label="Quantité minimale *" :value="old('minimum_quantity', 1)" min="1" required /><flux:input type="number" name="priority" label="Priorité *" :value="old('priority', 0)" required description="Le plus petit nombre est prioritaire." /></div>
            <div class="grid gap-4 sm:grid-cols-2"><flux:input type="datetime-local" name="started_at" label="Début (heure algérienne)" :value="old('started_at')" /><flux:input type="datetime-local" name="ended_at" label="Fin (heure algérienne)" :value="old('ended_at')" /></div>
            <p class="text-sm text-zinc-600">Laissez le début vide pour une promotion immédiate, la fin vide pour une durée indéterminée. Les dates sont affichées en heure algérienne.</p>
            <flux:button type="submit" variant="primary">Créer la promotion</flux:button>
        </form>
        <flux:table :paginate="$promotions"><flux:table.columns><flux:table.column>Promotion</flux:table.column><flux:table.column>Réduction</flux:table.column><flux:table.column>Quantité</flux:table.column><flux:table.column>Priorité</flux:table.column><flux:table.column>État</flux:table.column><flux:table.column>Actions</flux:table.column></flux:table.columns><flux:table.rows>
            @forelse ($promotions as $promotion)<flux:table.row :key="$promotion->uuid"><flux:table.cell>{{ $promotion->name }}</flux:table.cell><flux:table.cell>{{ $promotion->value }} {{ match((int) $promotion->discount_type) { 1 => '%', 2 => 'déduits / unité', 3 => 'prix / unité' } }}</flux:table.cell><flux:table.cell>{{ $promotion->minimum_quantity }}</flux:table.cell><flux:table.cell>{{ $promotion->priority }}</flux:table.cell><flux:table.cell>@if (! $promotion->is_active) Désactivée @elseif ($promotion->ended_at && $promotion->ended_at->lte(now())) Activée · Expirée @elseif ($promotion->started_at && $promotion->started_at->isFuture()) Activée · Programmée @else Activée · En cours @endif <div class="text-xs text-zinc-500">Début : {{ $promotion->started_at?->setTimezone('Africa/Algiers')->format('d/m/Y H:i') ?? 'Immédiat' }}<br>Fin : {{ $promotion->ended_at?->setTimezone('Africa/Algiers')->format('d/m/Y H:i') ?? 'Sans fin' }}</div></flux:table.cell><flux:table.cell><form method="POST" action="{{ route('tenant.admin.products.promotions.toggle', [$product->uuid, $promotion->uuid], false) }}">@csrf @method('PATCH')<input type="hidden" name="expected_state" value="{{ hash('sha256', json_encode($promotion->getRawOriginal(), JSON_THROW_ON_ERROR)) }}"><flux:button type="submit" size="sm">{{ $promotion->is_active ? 'Désactiver' : 'Activer' }}</flux:button></form></flux:table.cell></flux:table.row>
            @empty <flux:table.row><flux:table.cell colspan="6">Aucune promotion pour ce produit.</flux:table.cell></flux:table.row> @endforelse
        </flux:table.rows></flux:table>
        <flux:button :href="route('tenant.admin.products.edit', $product->uuid, false)">Retour au produit</flux:button>
    </div>
</x-tenant::layouts.app>

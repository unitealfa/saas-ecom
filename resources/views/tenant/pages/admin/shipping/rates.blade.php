@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Tarifs de livraison" :shop-name="$shopName">
    <div class="mx-auto max-w-6xl space-y-6">
        <div><flux:heading size="xl">Tarifs de livraison</flux:heading><flux:text>Définissez le prix de livraison à domicile par wilaya ou par commune.</flux:text></div>
        @if ($errors->any())<div role="alert" class="rounded-xl bg-red-50 p-4 text-red-800">{{ $errors->first() }}</div>@endif
        <form method="GET" class="flex flex-wrap items-end gap-3">
            <label class="grid gap-1 text-sm">Wilaya<select name="province_uuid" class="rounded-lg border border-indigo-200 p-2"><option value="">Toutes les wilayas</option>@foreach($options['provinces'] as $item)<option value="{{ $item['uuid'] }}" @selected($province === $item['uuid'])>{{ $item['name_fr'] }}</option>@endforeach</select></label>
            <flux:button type="submit">Afficher</flux:button>
        </form>
        @if ($canUpdate && $province)
            <form method="POST" action="{{ route('tenant.admin.shipping.rates.store', absolute: false) }}" class="flex flex-wrap items-end gap-3 rounded-xl border border-indigo-100 p-4">@csrf
                <input type="hidden" name="province_uuid" value="{{ $province }}">
                <label class="grid gap-1 text-sm">Zone<select name="municipality_uuid" class="rounded-lg border border-indigo-200 p-2"><option value="">Toute la wilaya</option>@foreach($options['municipalities'][$province] ?? [] as $item)<option value="{{ $item['uuid'] }}">{{ $item['name_fr'] }}</option>@endforeach</select></label>
                <flux:input name="amount" type="number" min="0" step="0.01" label="Prix (DZD)" required />
                <flux:button type="submit" variant="primary">Ajouter</flux:button>
            </form>
        @endif
        <flux:table :paginate="$rates"><flux:table.columns><flux:table.column>Wilaya</flux:table.column><flux:table.column>Zone</flux:table.column><flux:table.column>Prix (DZD)</flux:table.column><flux:table.column>Modification</flux:table.column></flux:table.columns><flux:table.rows>
            @forelse($rates as $rate)
                <flux:table.row :key="$rate->uuid"><flux:table.cell>{{ collect($options['provinces'])->firstWhere('uuid', $rate->province_uuid)['name_fr'] ?? 'Zone inactive' }}</flux:table.cell><flux:table.cell>{{ $rate->municipality_uuid ? (collect($options['municipalities'][$rate->province_uuid] ?? [])->firstWhere('uuid', $rate->municipality_uuid)['name_fr'] ?? 'Commune inactive') : 'Toute la wilaya' }}</flux:table.cell><flux:table.cell>{{ $rate->amount }}</flux:table.cell><flux:table.cell>
                    @if($canUpdate)<form method="POST" action="{{ route('tenant.admin.shipping.rates.store', absolute: false) }}" class="flex items-end gap-2">@csrf<input type="hidden" name="province_uuid" value="{{ $rate->province_uuid }}"><input type="hidden" name="municipality_uuid" value="{{ $rate->municipality_uuid }}"><input type="hidden" name="expected_amount" value="{{ $rate->amount }}"><input type="hidden" name="expected_uuid" value="{{ $rate->uuid }}"><label class="sr-only" for="rate-{{ $rate->uuid }}">Nouveau prix</label><input id="rate-{{ $rate->uuid }}" name="amount" type="number" min="0" step="0.01" value="{{ $rate->amount }}" required class="w-28 rounded-lg border border-indigo-200 p-2"><flux:button type="submit" size="sm" name="action" value="save">Enregistrer</flux:button><flux:button type="submit" size="sm" name="action" value="remove">Désactiver</flux:button></form>@endif
                </flux:table.cell></flux:table.row>
            @empty<flux:table.row><flux:table.cell colspan="4">Aucun tarif configuré.</flux:table.cell></flux:table.row>@endforelse
        </flux:table.rows></flux:table>
        <flux:text>Le tarif de la commune prime sur celui de la wilaya. Sans tarif applicable, la livraison est indisponible.</flux:text>
    </div>
</x-tenant::layouts.app>

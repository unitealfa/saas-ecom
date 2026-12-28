@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Tarifs de livraison" :shop-name="$shopName">
    <div class="mx-auto max-w-6xl space-y-6">
        <div><flux:heading size="xl">Tarifs de livraison</flux:heading><flux:text>Consultez les tarifs centraux des transporteurs choisis par la boutique et gérez séparément ses tarifs manuels.</flux:text></div>
        @if (session('status'))<flux:callout role="status">{{ session('status') }}</flux:callout>@endif
        @if ($errors->any())<div role="alert" class="rounded-xl bg-red-50 p-4 text-red-800">{{ $errors->first() }}</div>@endif
        <section class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5">
            <div><flux:heading size="lg">Transporteurs utilisés</flux:heading><flux:text>Choisissez les réseaux proposés aux clients. L’envoi API n’est pas encore relié : les commandes restent à saisir manuellement sur la plateforme du transporteur.</flux:text></div>
            @if ($canUpdate)
                <form method="POST" action="{{ route('tenant.admin.shipping.rates.carriers.update', absolute: false) }}" class="space-y-3">@csrf @method('PUT')
                    @forelse($carriers as $carrier)
                        <label class="flex items-start gap-3 rounded-lg border border-zinc-200 p-3">
                            <input type="checkbox" name="carriers[]" value="{{ $carrier['uuid'] }}" @checked($carrier['selected']) class="mt-1 rounded border-zinc-300">
                            <span><strong class="block">{{ $carrier['name'] }}</strong><span class="text-sm text-zinc-600">Les tarifs centraux disponibles apparaîtront ci-dessous. Aucun compte API ni envoi automatique n’est créé.</span></span>
                        </label>
                    @empty
                        <p class="text-sm text-zinc-600">Aucun transporteur actif dans le catalogue central.</p>
                    @endforelse
                    <flux:button type="submit" variant="primary">Enregistrer les transporteurs</flux:button>
                </form>
            @else
                <ul class="space-y-2">@foreach($carriers as $carrier) @if($carrier['selected'])<li>{{ $carrier['name'] }}</li>@endif @endforeach</ul>
            @endif
        </section>
        <form method="GET" class="flex flex-wrap items-end gap-3">
            <label class="grid gap-1 text-sm">Wilaya<select name="province_uuid" class="rounded-lg border border-indigo-200 p-2"><option value="">Toutes les wilayas</option>@foreach($options['provinces'] as $item)<option value="{{ $item['uuid'] }}" @selected($province === $item['uuid'])>{{ $item['name_fr'] }}</option>@endforeach</select></label>
            <flux:button type="submit">Afficher</flux:button>
        </form>
        <section class="space-y-3 rounded-xl border border-zinc-200 bg-white p-5">
            <div>
                <flux:heading size="lg">Grilles de référence</flux:heading>
                <flux:text>Les grilles centrales sont séparées par transporteur, service et mode. Seuls Livraison et Retour sont présentés ici ; le checkout client utilise uniquement le tarif de Livraison.</flux:text>
            </div>
            @if (collect($carriers)->contains(fn ($carrier) => $carrier['selected']))
                @if ($carrierRateGroups !== [])
                    <div class="grid gap-4 lg:grid-cols-2">
                        @foreach($referenceRatePage as $group)
                            <article class="min-w-0 overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                                <header class="flex flex-wrap items-start justify-between gap-3 border-b border-zinc-100 p-4 dark:border-zinc-700">
                                    <div class="min-w-0">
                                        <p class="text-xs font-medium uppercase tracking-wide text-zinc-500">{{ $group['carrier'] }}</p>
                                        <h3 class="font-semibold text-zinc-900 dark:text-zinc-100">{{ ['delivery' => 'Livraison', 'return' => 'Retour', 'pickup' => 'Collecte', 'exchange' => 'Échange', 'collection' => 'Recouvrement'][$group['service']] ?? $group['service'] }}</h3>
                                    </div>
                                    <flux:badge size="sm">{{ $group['delivery_mode'] === 'home' ? 'À domicile' : 'Bureau / stop desk' }}</flux:badge>
                                </header>
                                <div class="max-h-80 overflow-y-auto">
                                    <table class="w-full text-left text-sm">
                                        <thead class="sticky top-0 bg-zinc-50 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300"><tr><th scope="col" class="px-4 py-2 font-medium">Wilaya</th><th scope="col" class="px-4 py-2 text-right font-medium">Tarif</th></tr></thead>
                                        <tbody>
                                            @foreach($group['rates'] as $rate)
                                                <tr class="border-t border-zinc-100 dark:border-zinc-800"><td class="px-4 py-2">{{ $rate['province'] }}</td><td class="px-4 py-2 text-right font-medium tabular-nums">{{ $rate['amount'] }} {{ $rate['currency'] }}</td></tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </article>
                        @endforeach
                    </div>
                    {{ $referenceRatePage->links() }}
                @endif
                @if ($carriersWithoutRates !== [])
                    <p class="text-sm text-amber-800">Aucune grille centrale n’est disponible pour {{ implode(', ', $carriersWithoutRates) }}. Il faut d’abord importer ou saisir ses tarifs dans le catalogue central ; aucun tarif fictif n’est utilisé.</p>
                @endif
                @if ($carrierRateGroups === [] && $carriersWithoutRates === [])
                    <p class="text-sm text-zinc-600">Aucune grille centrale importée pour cette sélection.</p>
                @endif
                @if ($province && $carrierRateGroups !== [])
                    <flux:text>Filtre actif : {{ collect($options['provinces'])->firstWhere('uuid', $province)['name_fr'] ?? 'Wilaya sélectionnée' }}.</flux:text>
                @endif
            @else
                <p class="text-sm text-zinc-600">Sélectionnez et enregistrez au moins un transporteur ci-dessus pour afficher ses grilles centrales.</p>
            @endif
        </section>
        <section class="space-y-3 rounded-xl border border-zinc-200 bg-white p-5">
            <div><flux:heading size="lg">Livraison assurée par la boutique</flux:heading><flux:text>Ajoutez ou modifiez ici vos tarifs clients à domicile, par wilaya ou commune. Quand le client choisit la livraison par la boutique, le tarif communal prioritaire (sinon celui de la wilaya) est affiché comme référence au checkout. Le montant définitif reste confirmé par vous.</flux:text></div>
        @if ($canUpdate && $province)
            <form method="POST" action="{{ route('tenant.admin.shipping.rates.store', absolute: false) }}" class="flex flex-wrap items-end gap-3 rounded-xl border border-indigo-100 p-4">@csrf
                <input type="hidden" name="province_uuid" value="{{ $province }}">
                <label class="grid gap-1 text-sm">Zone<select name="municipality_uuid" class="rounded-lg border border-indigo-200 p-2"><option value="">Toute la wilaya</option>@foreach($options['municipalities'][$province] ?? [] as $item)<option value="{{ $item['uuid'] }}">{{ $item['name_fr'] }}</option>@endforeach</select></label>
                <flux:input name="amount" type="number" min="0" step="0.01" label="Frais de livraison à domicile (DZD)" required />
                <flux:button type="submit" variant="primary">Ajouter</flux:button>
            </form>
        @endif
        <flux:table :paginate="$rates"><flux:table.columns><flux:table.column>Wilaya</flux:table.column><flux:table.column>Zone</flux:table.column><flux:table.column>Prix (DZD)</flux:table.column><flux:table.column>Modification</flux:table.column></flux:table.columns><flux:table.rows>
            @forelse($rates as $rate)
                <flux:table.row :key="$rate->uuid"><flux:table.cell>{{ collect($options['provinces'])->firstWhere('uuid', $rate->province_uuid)['name_fr'] ?? 'Zone inactive' }}</flux:table.cell><flux:table.cell>{{ $rate->municipality_uuid ? (collect($options['municipalities'][$rate->province_uuid] ?? [])->firstWhere('uuid', $rate->municipality_uuid)['name_fr'] ?? 'Commune inactive') : 'Toute la wilaya' }}</flux:table.cell><flux:table.cell>{{ $rate->amount }}</flux:table.cell><flux:table.cell>
                    @if($canUpdate)<form method="POST" action="{{ route('tenant.admin.shipping.rates.store', absolute: false) }}" class="flex items-end gap-2">@csrf<input type="hidden" name="province_uuid" value="{{ $rate->province_uuid }}"><input type="hidden" name="municipality_uuid" value="{{ $rate->municipality_uuid }}"><input type="hidden" name="expected_amount" value="{{ $rate->amount }}"><input type="hidden" name="expected_uuid" value="{{ $rate->uuid }}"><label class="sr-only" for="rate-{{ $rate->uuid }}">Nouveau prix</label><input id="rate-{{ $rate->uuid }}" name="amount" type="number" min="0" step="0.01" value="{{ $rate->amount }}" required class="w-28 rounded-lg border border-indigo-200 p-2"><flux:button type="submit" size="sm" name="action" value="save">Enregistrer</flux:button><flux:button type="submit" size="sm" name="action" value="remove">Désactiver</flux:button></form>@endif
                </flux:table.cell></flux:table.row>
            @empty<flux:table.row><flux:table.cell colspan="4">Aucun tarif manuel configuré pour la boutique.</flux:table.cell></flux:table.row>@endforelse
        </flux:table.rows></flux:table>
        <flux:text>Ces tarifs couvrent uniquement la livraison aller à domicile. Ils ne configurent ni les tarifs Retour des transporteurs, ni les services Échange ou Collecte.</flux:text>
        </section>
    </div>
</x-tenant::layouts.app>

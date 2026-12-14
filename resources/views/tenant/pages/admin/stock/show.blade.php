@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Mouvements de stock" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-6">
        <div><flux:heading size="xl">{{ $variant->product->name }}</flux:heading><flux:text>{{ $variant->label }} · {{ $variant->sku }}</flux:text></div>
        @if ($errors->any())<flux:callout variant="danger">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</flux:callout>@endif
        <div class="grid gap-3 sm:grid-cols-4">@foreach (['Physique' => $variant->physical_stock, 'Réservé' => $variant->reserved_stock, 'Quarantaine' => $variant->quarantine_stock, 'Disponible' => $variant->physical_stock - $variant->reserved_stock] as $label => $value)<div class="rounded-xl border border-indigo-200 p-4 dark:border-indigo-800"><flux:text>{{ $label }}</flux:text><flux:heading size="lg">{{ $value }}</flux:heading></div>@endforeach</div>
        @if (! $consistent)<flux:callout variant="warning">Les soldes ne correspondent pas à leur historique. Un rapprochement est nécessaire avant tout mouvement.</flux:callout>@endif
        <section class="space-y-3 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">
            <flux:heading size="lg">Rapprochement des soldes</flux:heading>
            <flux:text>Comparaison des compteurs avec le journal et les réservations actives. Aucun solde n’est corrigé automatiquement.</flux:text>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                @foreach (['Physique selon le journal' => $totals['physical'], 'Réservé selon le journal' => $totals['reserved'], 'Quarantaine selon le journal' => $totals['quarantine'], 'Réservations actives' => $totals['active_reservations']] as $label => $value)
                    <div><flux:text>{{ $label }}</flux:text><flux:heading>{{ $value }}</flux:heading></div>
                @endforeach
            </div>
        </section>
        @can('record', \App\Models\Tenant\Products\ProductVariant::class)
            @if ($consistent)
                <form method="POST" action="{{ route('tenant.admin.stock.store', $variant->uuid, false) }}" class="space-y-4 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">@csrf
                    <flux:heading size="lg">{{ $hasHistory ? 'Enregistrer une réception' : 'Enregistrer le stock initial' }}</flux:heading>
                    <input type="hidden" name="type" value="{{ $hasHistory ? 2 : 1 }}"><input type="hidden" name="expected_state" value="{{ old('type') != 9 ? old('expected_state', $expectedState) : $expectedState }}"><input type="hidden" name="operation_uuid" value="{{ old('type') != 9 ? old('operation_uuid', $operationUuid) : $operationUuid }}">
                    <flux:input type="number" name="quantity" label="Quantité *" min="{{ $hasHistory ? 1 : 0 }}" max="2147483647" step="1" :value="old('type') != 9 ? old('quantity') : null" required />
                    <flux:textarea name="note" label="Note">{{ old('type') != 9 ? old('note') : '' }}</flux:textarea>
                    @can('variants', \App\Models\Tenant\Products\Product::class)<flux:text>Coût unitaire enregistré : {{ $variant->unit_cost }}</flux:text>@endcan
                    <flux:button type="submit" variant="primary">Enregistrer</flux:button>
                </form>
            @endif
        @endcan
        @can('adjust', \App\Models\Tenant\Products\ProductVariant::class)
            @if ($consistent && $hasHistory)
                <form method="POST" action="{{ route('tenant.admin.stock.store', $variant->uuid, false) }}" class="space-y-4 rounded-xl border border-indigo-200 p-5 dark:border-indigo-800">
                    @csrf
                    <flux:heading size="lg">Ajuster après inventaire</flux:heading>
                    <flux:text>Indiquez le nombre physique vendable réellement compté. Le mouvement enregistrera l’écart avec le stock actuel.</flux:text>
                    <input type="hidden" name="type" value="9">
                    <input type="hidden" name="expected_state" value="{{ old('type') == 9 ? old('expected_state', $expectedState) : $expectedState }}">
                    <input type="hidden" name="operation_uuid" value="{{ old('type') == 9 ? old('operation_uuid', $adjustmentUuid) : $adjustmentUuid }}">
                    <flux:input type="number" name="quantity" label="Quantité physique comptée *" min="0" max="2147483647" step="1" :value="old('type') == 9 ? old('quantity') : null" required />
                    <flux:textarea name="note" label="Motif de l’ajustement *" required>{{ old('type') == 9 ? old('note') : '' }}</flux:textarea>
                    <flux:button type="submit" variant="primary">Enregistrer l’ajustement</flux:button>
                </form>
            @endif
        @endcan
        <flux:heading size="lg">Historique</flux:heading>
        <flux:table :paginate="$movements"><flux:table.columns><flux:table.column>Date</flux:table.column><flux:table.column>Type</flux:table.column><flux:table.column>Physique</flux:table.column><flux:table.column>Réservé</flux:table.column><flux:table.column>Quarantaine</flux:table.column><flux:table.column>Note</flux:table.column></flux:table.columns><flux:table.rows>
            @forelse ($movements as $movement)<flux:table.row :key="$movement->uuid"><flux:table.cell>{{ $movement->created_at }}</flux:table.cell><flux:table.cell>{{ match((int) $movement->type) { 1 => 'Initial', 2 => 'Réception', 3 => 'Réservation', 4 => 'Libération', 5 => 'Expédition', 6 => 'Réception retour', 7 => 'Réintégration retour', 8 => 'Perte retour', 9 => 'Ajustement', 10 => 'Contrepassation', 11 => 'Manquant retour', default => 'Mouvement' } }}</flux:table.cell><flux:table.cell>{{ $movement->physical_before }} → {{ $movement->physical_after }}</flux:table.cell><flux:table.cell>{{ $movement->reserved_before }} → {{ $movement->reserved_after }}</flux:table.cell><flux:table.cell>{{ $movement->quarantine_before }} → {{ $movement->quarantine_after }}</flux:table.cell><flux:table.cell class="whitespace-normal">{{ $movement->note ?? '—' }}</flux:table.cell></flux:table.row>
            @empty <flux:table.row><flux:table.cell colspan="6">Aucun mouvement enregistré.</flux:table.cell></flux:table.row> @endforelse
        </flux:table.rows></flux:table>
        <flux:button :href="route('tenant.admin.stock.index', absolute: false)">Retour au stock</flux:button>
    </div>
</x-tenant::layouts.app>

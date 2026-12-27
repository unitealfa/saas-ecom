@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app title="Commandes" :shop-name="$shopName">
    <div class="mx-auto max-w-6xl space-y-6">
        <div><flux:heading size="xl">Commandes</flux:heading><flux:text>Consultez les commandes et leur état de confirmation.</flux:text></div>
        <flux:table :paginate="$orders"><flux:table.columns><flux:table.column>Commande</flux:table.column><flux:table.column>Client</flux:table.column><flux:table.column>État</flux:table.column><flux:table.column>Total</flux:table.column><flux:table.column>Actions</flux:table.column></flux:table.columns><flux:table.rows>
            @forelse ($orders as $order)<flux:table.row :key="$order->uuid"><flux:table.cell variant="strong">{{ $order->number }}</flux:table.cell><flux:table.cell>{{ $order->recipient_first_name }} {{ $order->recipient_last_name }}</flux:table.cell><flux:table.cell>{{ $order->cancelled_at ? 'Annulée' : ([1 => 'À confirmer', 2 => 'Confirmée', 5 => 'Brouillon'][$order->commercial_status] ?? 'En cours') }}</flux:table.cell><flux:table.cell>{{ $order->order_total }} {{ $order->currency }}</flux:table.cell><flux:table.cell><flux:button size="sm" :href="route('tenant.admin.orders.show', $order->uuid, false)">Consulter</flux:button></flux:table.cell></flux:table.row>
            @empty<flux:table.row><flux:table.cell colspan="5">Aucune commande.</flux:table.cell></flux:table.row>@endforelse
        </flux:table.rows></flux:table>
    </div>
</x-tenant::layouts.app>

@php($shopName = \App\Models\Tenant\Shop\Shop::sole()->shop_name)
<x-tenant::layouts.app :title="'Commande '.$order->number" :shop-name="$shopName">
    <div class="mx-auto max-w-5xl space-y-6">
        <flux:button :href="route('tenant.admin.orders.index', absolute: false)" icon="arrow-left">Commandes</flux:button>
        <div><flux:heading size="xl">Commande {{ $order->number }}</flux:heading><flux:text>{{ $order->cancelled_at ? 'Annulée' : ([1 => 'À confirmer', 2 => 'Confirmée', 5 => 'Brouillon'][$order->commercial_status] ?? 'En cours') }}</flux:text></div>
        @if($errors->any())<div role="alert" class="rounded-xl bg-red-50 p-4 text-red-800">{{ $errors->first() }}</div>@endif
        <section class="space-y-2 rounded-xl border border-indigo-100 p-5"><flux:heading>Client et livraison</flux:heading><p>{{ $order->recipient_first_name }} {{ $order->recipient_last_name }} · {{ $order->phone }}</p><p>{{ $order->address }}, {{ $order->municipality_name }}, {{ $order->province_name }}</p><p>Livraison : {{ $order->customer_shipping_fee }} {{ $order->currency }}</p></section>
        <flux:table><flux:table.columns><flux:table.column>Produit</flux:table.column><flux:table.column>Variante</flux:table.column><flux:table.column>Quantité</flux:table.column><flux:table.column>Total</flux:table.column></flux:table.columns><flux:table.rows>@foreach($items as $item)<flux:table.row><flux:table.cell>{{ $item->product_name }} @if($item->customization_text)<p>{{ $item->customization_text }}</p>@endif</flux:table.cell><flux:table.cell>{{ $item->variant_name }} · {{ $item->sku }}</flux:table.cell><flux:table.cell>{{ $item->quantity }}</flux:table.cell><flux:table.cell>{{ $item->line_total }} {{ $order->currency }}</flux:table.cell></flux:table.row>@endforeach</flux:table.rows></flux:table>
        <p class="font-semibold">Total : {{ $order->order_total }} {{ $order->currency }}</p>
        @if($canConfirm && ! $order->cancelled_at && (int) $order->commercial_status === 1)
            <form method="POST" action="{{ route('tenant.admin.orders.confirm', $order->uuid, false) }}" class="space-y-3 rounded-xl border border-indigo-100 p-5">@csrf<input type="hidden" name="expected_version" value="{{ $order->lock_version }}"><input type="hidden" name="revision_uuid" value="{{ $order->revision_uuid }}"><flux:heading>Confirmer la commande</flux:heading><label class="flex items-center gap-2"><input type="checkbox" name="customer_agreed" value="1" required> Le client a confirmé les articles et le total après échange.</label><flux:button type="submit" variant="primary">Confirmer</flux:button></form>
        @endif
        @if($order->cancelled_at && $order->cancellation_reason)<p>Motif : {{ $order->cancellation_reason }}</p>@endif
        @if($canCancel && ! $order->cancelled_at && (int) $order->commercial_status === 1 && $order->confirmed_revision_id === null)
            <form method="POST" action="{{ route('tenant.admin.orders.cancel', $order->uuid, false) }}" class="space-y-3 rounded-xl border border-indigo-100 p-5">@csrf<input type="hidden" name="expected_version" value="{{ $order->lock_version }}"><flux:heading>Annuler la commande</flux:heading><flux:text>Le stock réservé sera libéré.</flux:text><flux:textarea name="reason" label="Motif (facultatif)" maxlength="4000" /><flux:button type="submit" variant="danger">Annuler et libérer le stock</flux:button></form>
        @endif
    </div>
</x-tenant::layouts.app>

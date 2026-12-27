<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Mes commandes</title>@vite('resources/css/app.css')</head>
<body class="min-h-screen bg-indigo-50 text-indigo-950"><main class="mx-auto max-w-3xl space-y-6 px-4 py-12">
    <a href="{{ route('tenant.storefront.customer.profile', absolute: false) }}" class="text-sm font-semibold text-indigo-700">← Mon compte</a>
    <h1 class="text-3xl font-semibold">Mes commandes</h1>
    @if(session('status'))<p role="status" class="rounded-xl bg-white p-4">{{ session('status') }}</p>@endif
    @forelse($orders as $order)
        <article class="space-y-3 rounded-2xl bg-white p-6 shadow-sm">
            <div class="flex flex-wrap justify-between gap-2"><h2 class="font-semibold">Commande {{ $order->number }}</h2><span>{{ $order->cancelled_at ? 'Annulée' : ([1 => 'À confirmer', 2 => 'Confirmée'][$order->commercial_status] ?? 'En cours') }}</span></div>
            <p class="text-sm text-indigo-700">{{ $order->created_at }}</p>
            <ul class="space-y-2">@foreach($items[$order->revision_id] ?? [] as $item)<li class="flex justify-between gap-4"><span>{{ $item->product_name }} · {{ $item->variant_name }} × {{ $item->quantity }}@if($item->customization_text)<span class="block text-sm">Personnalisation : {{ $item->customization_text }}</span>@endif</span><span>{{ $item->line_total }} {{ $order->currency }}</span></li>@endforeach</ul>
            <p class="font-semibold">Total : {{ $order->order_total }} {{ $order->currency }}</p>
        </article>
    @empty<p class="rounded-2xl bg-white p-6">Vous n’avez pas encore de commande.</p>@endforelse
    {{ $orders->links() }}
</main></body></html>

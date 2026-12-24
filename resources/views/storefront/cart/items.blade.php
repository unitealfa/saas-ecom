<section aria-labelledby="cart-items-title" class="min-w-0 space-y-4">
    <h2 id="cart-items-title" class="text-xl font-semibold">Articles</h2>
    <ul class="{{ $cartLayout === 'compact' ? 'divide-y divide-zinc-200 overflow-hidden rounded-xl border border-zinc-200 bg-white' : 'space-y-3' }}">
        @foreach ($lines as $line)
            <li class="{{ $cartLayout === 'compact' ? 'p-4' : 'rounded-xl border border-zinc-200 bg-white p-4 shadow-sm' }} space-y-4">
                <div class="flex items-start gap-3">
                    <div class="grid h-16 w-16 shrink-0 place-items-center overflow-hidden rounded-lg bg-zinc-100">
                        @if ($line['image'] ?? null)
                            <img src="{{ $line['image'] }}" alt="" loading="lazy" class="h-full w-full object-cover">
                        @else
                            <img src="{{ asset('images/storefront/product-placeholder.svg') }}" alt="" class="h-8 w-8">
                        @endif
                    </div>
                    <div class="min-w-0 flex-1">
                        <h3 class="break-words font-semibold">
                            @if ($line['url'] ?? null)<a class="underline-offset-4 hover:underline" href="{{ $line['url'] }}">{{ $line['name'] }}</a>
                            @else {{ $line['name'] }} @endif
                        </h3>
                        @if ($line['variant'])<p class="break-words text-sm text-zinc-600">{{ $line['variant'] }}</p>@endif
                        @if ($line['customization'])<p class="whitespace-pre-line break-words text-sm text-zinc-600">{{ $line['customization'] }}</p>@endif
                    </div>
                    <div class="text-right">
                        @if ($line['quote'])
                            <p class="font-semibold">{{ $line['quote']['subtotal'] }} {{ $currency }}</p>
                            @if (isset($line['quote']['price']))<p class="text-xs text-zinc-600">{{ $line['quote']['price'] }} {{ $currency }} / unité</p>@endif
                        @else
                            <p class="text-sm font-medium text-amber-800">Indisponible</p>
                        @endif
                    </div>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <form method="POST" action="{{ route('tenant.storefront.cart.update', $line['uuid'], absolute: false) }}" class="flex flex-wrap items-end gap-2">
                        @csrf @method('PATCH')
                        <label class="grid gap-1 text-sm">Quantité
                            <input name="quantity" type="number" min="1" max="2147483647" step="1" required value="{{ $line['quantity'] }}"
                                   class="w-24 rounded-md border border-zinc-300 bg-white px-3 py-2 focus-visible:outline-2">
                        </label>
                        <button type="submit" class="rounded-md border border-zinc-300 px-3 py-2 text-sm font-medium hover:bg-zinc-100 focus-visible:outline-2">Mettre à jour</button>
                    </form>
                    <form method="POST" action="{{ route('tenant.storefront.cart.remove', $line['uuid'], absolute: false) }}">
                        @csrf @method('DELETE')
                        <button type="submit" aria-label="Retirer {{ $line['name'] }}" class="rounded-md px-3 py-2 text-sm font-medium text-red-700 hover:bg-red-50 focus-visible:outline-2">Retirer</button>
                    </form>
                </div>
            </li>
        @endforeach
    </ul>
</section>

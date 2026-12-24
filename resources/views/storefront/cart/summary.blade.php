<aside aria-labelledby="cart-summary-title" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 shadow-sm {{ $cartLayout === 'sidebar' ? 'lg:sticky lg:top-4 lg:self-start' : '' }}">
    <h2 id="cart-summary-title" class="text-xl font-semibold">Récapitulatif</h2>
    <dl class="space-y-3 text-sm">
        <div class="flex justify-between gap-3"><dt class="text-zinc-600">Lignes</dt><dd>{{ count($lines) }}</dd></div>
        <div class="flex justify-between gap-3 border-t border-zinc-200 pt-3 font-semibold">
            <dt>Sous-total disponible</dt><dd>{{ $total }} {{ $currency }}</dd>
        </div>
    </dl>
    @if (collect($lines)->contains(fn ($line) => $line['quote'] === null))
        <p class="rounded-md bg-amber-50 p-3 text-sm text-amber-900">Les articles indisponibles sont exclus du sous-total.</p>
    @endif
    <p class="text-sm text-zinc-600">Les prix sont recalculés à chaque consultation. Les frais de livraison ne sont pas inclus.</p>
    @if ($expires_at)
        <p class="text-xs text-zinc-600">Expiration du panier : {{ $expires_at }} (heure du serveur).</p>
    @endif
    @if (count($lines) > 0 && ! collect($lines)->contains(fn ($line) => $line['quote'] === null))
        <a href="{{ route('tenant.storefront.checkout.prepare', absolute: false) }}"
           class="inline-flex w-full items-center justify-center rounded-lg bg-zinc-900 px-4 py-3 font-semibold text-white hover:bg-zinc-700 focus-visible:outline-2">
            Passer commande
        </a>
    @else
        <button type="button" disabled class="w-full cursor-not-allowed rounded-lg bg-zinc-200 px-4 py-3 font-semibold text-zinc-600">Passer commande</button>
        <p class="text-sm text-zinc-600">Ajoutez des articles disponibles pour continuer.</p>
    @endif
</aside>

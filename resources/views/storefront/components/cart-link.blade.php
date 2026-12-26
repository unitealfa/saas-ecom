@php
    $cartSpacing = [
        'compact' => 'px-2 py-1',
        'normal' => 'px-3 py-2',
        'spacious' => 'px-4 py-3',
    ][$cartStyle['spacing'] ?? 'normal'] ?? 'px-3 py-2';
@endphp
<a href="{{ route('tenant.storefront.cart', absolute: false) }}"
   class="inline-flex shrink-0 items-center gap-2 rounded-md border border-current font-medium {{ $cartSpacing }} focus-visible:outline-2 focus-visible:outline-offset-2"
   @if (request()->routeIs('tenant.storefront.cart')) aria-current="page" @endif>
    <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5">
        <path d="M2 3h2l2.4 12h12.7l2-9H5"/>
        <circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/>
    </svg>
    <span>Mon panier</span>
</a>
<a href="{{ route('tenant.storefront.customer.login', absolute: false) }}"
   class="inline-flex shrink-0 items-center gap-2 rounded-md font-medium {{ $cartSpacing }} focus-visible:outline-2 focus-visible:outline-offset-2">
    <span>Mon compte</span>
</a>

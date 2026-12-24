<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\VerificationStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Central\Domains\Domain;
use App\Services\Tenant\Storefront\GuestCart;
use App\Services\Tenant\Shop\ShopProfileCatalog;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Stancl\Tenancy\Resolvers\DomainTenantResolver;

final class GuestCartController extends Controller
{
    private function guard(): void
    {
        $domain = DomainTenantResolver::$currentDomain;
        abort_unless(tenancy()->initialized && $domain instanceof Domain
            && $domain->verification_status === VerificationStatusEnum::VERIFIED, 404);
    }

    public function show(
        Request $request,
        GuestCart $cart,
        ShopProfileCatalog $profiles,
        \App\Services\Tenant\Storefront\PublicCatalog $catalog,
        \App\Services\Tenant\Storefront\AppearanceService $appearance,
    ) {
        $this->guard();
        $profile = $profiles->publicProfile();
        $templates = \Illuminate\Support\Facades\Schema::connection('tenant')->hasTable('storefront_appearances')
            ? $appearance->published() : [];
        $data = ['profile' => $profile, 'categories' => $catalog->navigation(), 'active_page' => 'cart'];

        $cartTemplate = app(\App\Services\Tenant\Storefront\TemplateRegistry::class)->forDisplay('cart', $templates['cart'] ?? 'classic');

        return response()->view('storefront.cart.show', $cart->read($request->cookie(GuestCart::COOKIE)) + ['cartTemplate' => $cartTemplate,
            'currency' => $profile['currency'] ?? 'DZD', 'data' => $data, 'templates' => $templates,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function cartCookie(Request $request, string $token, GuestCart $cart): Cookie
    {
        return Cookie::create(GuestCart::COOKIE, $token, $cart->cookieExpiresAt())
            ->withPath('/')->withDomain(null)->withSecure($request->isSecure())->withHttpOnly(true)->withSameSite('lax');
    }

    public function add(Request $request, string $product, GuestCart $cart)
    {
        $this->guard();
        $data = $request->validate([
            'variant_uuid' => ['required', 'uuid'],
            'quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'customization' => ['nullable', 'string', 'max:4000'],
        ]);
        $token = $cart->add($request->cookie(GuestCart::COOKIE), $product, $data['variant_uuid'],
            (int) $data['quantity'], $data['customization'] ?? null);
        $cookie = $this->cartCookie($request, $token, $cart);

        return response()->json(['message' => 'Produit ajouté au panier.'])
            ->withCookie($cookie)->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, string $line, GuestCart $cart)
    {
        $this->guard();
        $data = $request->validate(['quantity' => ['required', 'integer', 'min:1', 'max:2147483647']]);
        $cart->change($request->cookie(GuestCart::COOKIE), $line, (int) $data['quantity']);

        return to_route('tenant.storefront.cart')->with('cart_status', 'Quantité mise à jour.')
            ->withCookie($this->cartCookie($request, $request->cookie(GuestCart::COOKIE), $cart));
    }

    public function remove(Request $request, string $line, GuestCart $cart)
    {
        $this->guard();
        $cart->change($request->cookie(GuestCart::COOKIE), $line, null);

        return to_route('tenant.storefront.cart')->with('cart_status', 'Article retiré.')
            ->withCookie($this->cartCookie($request, $request->cookie(GuestCart::COOKIE), $cart));
    }
}

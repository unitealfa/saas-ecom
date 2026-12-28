<?php

namespace App\Http\Middleware\Tenant;

use App\Models\Tenant\Customers\Customer;
use App\Models\Tenant\Shop\Shop;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class EnsureStorefrontCustomer
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(tenancy()->initialized, 403);
        $shop = Shop::where('singleton', 1)->sole();
        abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
        $customer = $request->session()->get('customer_tenant') === (string) tenant()->getTenantKey()
            ? Auth::guard('customer')->user() : null;
        $customer = $customer instanceof Customer ? $customer : null;
        if ($shop->checkout_requires_account && $customer === null) {
            $request->session()->put('customer_return_checkout', (string) tenant()->getTenantKey());

            return to_route('tenant.storefront.customer.login')->with('status', 'Connectez-vous pour poursuivre votre commande.');
        }
        $request->attributes->set('checkout_customer', $customer);

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware\Tenant;

use App\Models\Tenant\Customers\Customer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class EnsureStorefrontCustomer
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(tenancy()->initialized, 403);
        if ($request->session()->get('customer_tenant') !== (string) tenant()->getTenantKey()
            || ! Auth::guard('customer')->user() instanceof Customer) {
            $request->session()->put('customer_return_checkout', (string) tenant()->getTenantKey());
            return to_route('tenant.storefront.customer.login')->with('status', 'Connectez-vous pour poursuivre votre commande.');
        }
        return $next($request);
    }
}

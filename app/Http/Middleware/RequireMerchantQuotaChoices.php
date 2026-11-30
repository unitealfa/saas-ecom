<?php

namespace App\Http\Middleware;

use App\Models\Tenant\Users\User as TenantUser;
use App\Services\Tenant\Authorization\TenantAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireMerchantQuotaChoices
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('logout', 'tenant.logout') || ($request->routeIs('owner.quota-choices.*', '*.owner.quota-choices.*')
            && ! $request->routeIs('*.quota-choices.restore'))) {
            return $next($request);
        }

        if (tenancy()->initialized) {
            $actor = $request->user('tenant');
            $owner = $actor instanceof TenantUser && $actor->central_user_uuid !== null && TenantAccess::isOwner($actor)
                ? tenant()->owner : null;
        } else {
            $owner = $request->user('central');
        }

        if ($owner && $owner->getConnection()->table('merchant_quota_choices')->where('user_id', $owner->id)->exists()) {
            $destination = route('owner.quota-choices.show');
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Terminez le choix de vos quotas.', 'redirect' => $destination], 403);
            }

            return redirect()->to($destination, 303);
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Controllers\Central\Owner\Tenants;

use App\Http\Controllers\Controller;
use App\Models\Central\Users\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class TenantOwnerLogoutController extends Controller
{
    public function __invoke(Request $request, string $owner): RedirectResponse
    {
        $actor = Auth::guard('central')->user();
        if ($actor instanceof User && hash_equals($actor->uuid, $owner)) {
            Auth::guard('central')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return to_route('login')->withHeaders(['Cache-Control' => 'no-store']);
    }
}

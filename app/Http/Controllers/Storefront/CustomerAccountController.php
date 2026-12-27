<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Customers\Customer;
use App\Services\Central\Users\PhoneNumberNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CustomerAccountController extends Controller
{
    public function show(Request $request)
    {
        if ($request->query('checkout') === '1') {
            $request->session()->put('customer_return_checkout', (string) tenant()->getTenantKey());
        }
        if ($request->session()->get('customer_tenant') === (string) tenant()->getTenantKey()
            && Auth::guard('customer')->check()) {
            return to_route('tenant.storefront.customer.profile');
        }

        return response()->view('storefront.customer.auth')->header('Cache-Control', 'private, no-store');
    }

    public function requestCode(Request $request, PhoneNumberNormalizer $phones)
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'register' => ['nullable', 'in:1'],
            'first_name' => ['required_if:register,1', 'nullable', 'string', 'max:100'],
            'last_name' => ['required_if:register,1', 'nullable', 'string', 'max:100'],
            'phone' => ['required_if:register,1', 'nullable', 'string', 'max:255'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $register = ($data['register'] ?? null) === '1';
        if ($register) {
            $data['phone'] = $phones->normalize($data['phone'], 'DZ');
            foreach (['first_name', 'last_name'] as $field) {
                $data[$field] = trim($data[$field]);
                if ($data[$field] === '') {
                    throw ValidationException::withMessages([$field => 'Ce champ est obligatoire.']);
                }
            }
        }
        $code = (string) random_int(100000, 999999);
        $uuid = (string) Str::uuid();
        $existing = Customer::where('email', $email)->exists();
        DB::connection('tenant')->table('customer_login_codes')->insert([
            'uuid' => $uuid, 'email' => $email, 'code_hash' => Hash::make($code),
            'first_name' => $register && ! $existing ? $data['first_name'] : null,
            'last_name' => $register && ! $existing ? $data['last_name'] : null,
            'phone' => $register && ! $existing ? $data['phone'] : null,
            'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $request->session()->put('customer_code', ['uuid' => $uuid, 'tenant' => (string) tenant()->getTenantKey()]);
        if ($existing || $register) {
            try {
                Mail::raw("Votre code de connexion est : {$code}. Il expire dans 10 minutes.", function ($message) use ($email): void {
                    $message->to($email)->subject('Votre code de connexion');
                });
            } catch (\Throwable) {
                // Do not expose mail errors or the verification code to visitors or logs.
                return back()->withErrors(['email' => 'L’envoi du code est indisponible. Réessayez plus tard.']);
            }
        }

        return to_route('tenant.storefront.customer.verify')->with('status', 'Si ce compte peut être utilisé, un code a été envoyé.');
    }

    public function showCode()
    {
        return response()->view('storefront.customer.verify')->header('Cache-Control', 'private, no-store');
    }

    public function verify(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        $challenge = $request->session()->get('customer_code');
        if (! is_array($challenge) || ($challenge['tenant'] ?? null) !== (string) tenant()->getTenantKey()) {
            throw ValidationException::withMessages(['code' => 'Demandez un nouveau code.']);
        }
        $customer = DB::connection('tenant')->transaction(function () use ($challenge, $data) {
            $db = DB::connection('tenant');
            $row = $db->table('customer_login_codes')->where('uuid', $challenge['uuid'])->lockForUpdate()->first();
            if (! $row || now()->greaterThanOrEqualTo($row->expires_at) || $row->attempts >= 5) {
                return null;
            }
            if (! Hash::check($data['code'], $row->code_hash)) {
                $db->table('customer_login_codes')->where('id', $row->id)->increment('attempts');

                return null;
            }
            $customer = Customer::where('email', $row->email)->lockForUpdate()->first();
            if (! $customer && $row->first_name !== null) {
                $db->table('customers')->insertOrIgnore(['uuid' => (string) Str::uuid(), 'email' => $row->email,
                    'first_name' => $row->first_name, 'last_name' => $row->last_name, 'phone' => $row->phone,
                    'created_at' => now(), 'updated_at' => now()]);
                $customer = Customer::where('email', $row->email)->lockForUpdate()->first();
            }
            $db->table('customer_login_codes')->where('id', $row->id)->delete();

            return $customer;
        }, 3);
        if (! $customer) {
            throw ValidationException::withMessages(['code' => 'Code invalide ou expiré.']);
        }
        $request->session()->forget('customer_code');
        $request->session()->regenerate();
        Auth::guard('customer')->login($customer);
        $request->session()->put('customer_tenant', (string) tenant()->getTenantKey());

        if ($request->session()->pull('customer_return_checkout') === (string) tenant()->getTenantKey()) {
            return to_route('tenant.storefront.checkout.prepare');
        }

        return to_route('tenant.storefront.customer.profile');
    }

    public function profile(Request $request)
    {
        $customer = $this->customer($request);

        return response()->view('storefront.customer.profile', compact('customer'))->header('Cache-Control', 'private, no-store');
    }

    public function orders(Request $request)
    {
        $customer = $this->customer($request);
        $db = DB::connection('tenant');
        $orders = $db->table('orders as o')->join('order_revisions as r', function ($join): void {
            $join->on('r.id', '=', 'o.current_revision_id')->on('r.order_id', '=', 'o.id');
        })->where('o.customer_id', $customer->id)->whereIn('o.commercial_status', [1, 2])->orderByDesc('o.id')
            ->paginate(20, ['o.uuid', 'o.number', 'o.commercial_status', 'o.cancelled_at', 'o.created_at', 'r.id as revision_id', 'r.order_total', 'r.currency']);
        $items = $db->table('order_items')->whereIn('revision_id', $orders->getCollection()->pluck('revision_id'))
            ->orderBy('id')->get(['revision_id', 'product_name', 'variant_name', 'quantity', 'line_total', 'customization_text'])->groupBy('revision_id');

        return response()->view('storefront.customer.orders', compact('orders', 'items'))->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, PhoneNumberNormalizer $phones)
    {
        $customer = $this->customer($request);
        $data = $request->validate(['first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'], 'phone' => ['required', 'string', 'max:255']]);
        foreach (['first_name', 'last_name'] as $field) {
            $data[$field] = trim($data[$field]);
            if ($data[$field] === '') {
                throw ValidationException::withMessages([$field => 'Ce champ est obligatoire.']);
            }
        }
        $data['phone'] = $phones->normalize($data['phone'], 'DZ');
        $customer->update($data);

        return to_route('tenant.storefront.customer.profile')->with('status', 'Votre profil a été mis à jour.');
    }

    public function logout(Request $request)
    {
        $this->customer($request);
        Auth::guard('customer')->logout();
        $request->session()->forget('customer_tenant');
        $request->session()->regenerate();

        return to_route('tenant.home');
    }

    private function customer(Request $request): Customer
    {
        abort_unless($request->session()->get('customer_tenant') === (string) tenant()->getTenantKey(), 403);
        $customer = Auth::guard('customer')->user();
        abort_unless($customer instanceof Customer, 403);

        return $customer;
    }
}

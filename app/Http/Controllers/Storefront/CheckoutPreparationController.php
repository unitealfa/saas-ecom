<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\VerificationStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Central\Domains\Domain;
use App\Services\Central\Geography\GeographyCatalog;
use App\Services\Central\Users\PhoneNumberNormalizer;
use App\Services\Tenant\Shop\ShopProfileCatalog;
use App\Services\Tenant\Storefront\GuestCart;
use App\Services\Tenant\Shipping\CustomerShippingRates;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Stancl\Tenancy\Resolvers\DomainTenantResolver;

final class CheckoutPreparationController extends Controller
{
    private function cart(Request $request, GuestCart $cart): array
    {
        $domain = DomainTenantResolver::$currentDomain;
        abort_unless(tenancy()->initialized && $domain instanceof Domain
            && $domain->verification_status === VerificationStatusEnum::VERIFIED, 404);

        return $cart->read($request->cookie(GuestCart::COOKIE));
    }

    private function usable(array $cart): bool
    {
        return count($cart['lines']) > 0
            && ! collect($cart['lines'])->contains(fn (array $line): bool => $line['quote'] === null);
    }

    public function show(Request $request, GuestCart $cart, ShopProfileCatalog $profiles, GeographyCatalog $geography)
    {
        $basket = $this->cart($request, $cart);
        if (! $this->usable($basket)) {
            return to_route('tenant.storefront.cart')->with('cart_status', 'Vérifiez les articles du panier avant de continuer.');
        }
        $options = $geography->shopAddressOptions();
        $province = $request->query('province_uuid');
        abort_unless($province === null || (is_string($province)
            && collect($options['provinces'])->contains('uuid', $province)), 404);

        return response()->view('storefront.checkout.prepare', [
            'basket' => $basket, 'profile' => $profiles->publicProfile(), 'options' => $options,
            'province' => $province, 'input' => [], 'review' => null, 'shippingFee' => null, 'orderTotal' => null, 'errors' => new \Illuminate\Support\MessageBag,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function review(Request $request, GuestCart $cart, ShopProfileCatalog $profiles,
        GeographyCatalog $geography, PhoneNumberNormalizer $phones, CustomerShippingRates $rates)
    {
        $basket = $this->cart($request, $cart);
        if (! $this->usable($basket)) {
            return to_route('tenant.storefront.cart')->with('cart_status', 'Vérifiez les articles du panier avant de continuer.');
        }
        $options = $geography->shopAddressOptions();
        $input = $request->only(['first_name', 'last_name', 'phone', 'province_uuid', 'municipality_uuid', 'address']);
        $validator = Validator::make($input, [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:255'],
            'province_uuid' => ['required', 'uuid'],
            'municipality_uuid' => ['required', 'uuid'],
            'address' => ['required', 'string', 'max:1000'],
        ]);
        $data = null;
        if (! $validator->fails()) {
            $data = $validator->validated();
            if (! collect($options['provinces'])->contains('uuid', $data['province_uuid'])
                || ! $geography->belongsTo($data['municipality_uuid'], $data['province_uuid'])) {
                $validator->errors()->add('municipality_uuid', 'Choisissez une commune de la wilaya sélectionnée.');
            }
            try {
                $data['phone'] = $phones->normalize($data['phone'], 'DZ');
            } catch (ValidationException $exception) {
                $validator->errors()->add('phone', 'Saisissez un numéro algérien valide.');
            }
        }
        $errors = $validator->errors();
        $shippingFee = null;
        $orderTotal = null;
        if ($errors->isEmpty()) {
            $shippingFee = $rates->find($data['province_uuid'], $data['municipality_uuid']);
            if ($shippingFee === null) {
                $errors->add('municipality_uuid', 'La livraison à domicile est indisponible pour cette commune.');
            } else {
                $orderTotal = (string) BigDecimal::of($basket['total'])->plus($shippingFee)->toScale(2);
            }
        }
        $province = is_string($input['province_uuid'] ?? null) ? $input['province_uuid'] : null;

        return response()->view('storefront.checkout.prepare', [
            'basket' => $basket, 'profile' => $profiles->publicProfile(), 'options' => $options,
            'province' => $province, 'input' => array_map(fn ($value): string => is_string($value) ? $value : '', $input), 'errors' => $errors,
            'review' => $errors->isEmpty() ? $data : null, 'shippingFee' => $shippingFee, 'orderTotal' => $orderTotal,
        ], $errors->isEmpty() ? 200 : 422)->header('Cache-Control', 'private, no-store');
    }
}

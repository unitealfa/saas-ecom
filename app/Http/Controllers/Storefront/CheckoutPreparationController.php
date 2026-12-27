<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\VerificationStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Central\Domains\Domain;
use App\Services\Central\Geography\GeographyCatalog;
use App\Services\Central\Users\PhoneNumberNormalizer;
use App\Services\Tenant\Orders\CartCheckout;
use App\Services\Tenant\Shipping\CustomerShippingRates;
use App\Services\Tenant\Shop\ShopProfileCatalog;
use App\Services\Tenant\Storefront\GuestCart;
use App\Services\Tenant\Storefront\LandingPageManager;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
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

        $customer = $request->attributes->get('checkout_customer');

        return response()->view('storefront.checkout.prepare', [
            'basket' => $basket, 'profile' => $profiles->publicProfile(), 'options' => $options,
            'customer' => $customer, 'province' => $province, 'input' => [
                'first_name' => $customer?->first_name ?? '',
                'last_name' => $customer?->last_name ?? '',
                'phone' => $customer?->phone ?? '',
                'email' => $customer?->email ?? '',
            ], 'review' => null, 'shippingFee' => null, 'orderTotal' => null, 'errors' => new MessageBag,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function review(Request $request, GuestCart $cart, ShopProfileCatalog $profiles,
        GeographyCatalog $geography, PhoneNumberNormalizer $phones, CustomerShippingRates $rates, LandingPageManager $pages)
    {
        $request->session()->forget('checkout_review');
        $basket = $this->cart($request, $cart);
        if (! $this->usable($basket)) {
            return to_route('tenant.storefront.cart')->with('cart_status', 'Vérifiez les articles du panier avant de continuer.');
        }
        $options = $geography->shopAddressOptions();
        $input = $request->only(['first_name', 'last_name', 'phone', 'email', 'province_uuid', 'municipality_uuid', 'address']);
        $validator = Validator::make($input, [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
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
        $termsHash = null;
        if ($errors->isEmpty()) {
            $terms = $pages->salesTerms();
            $text = trim((string) ($terms?->content['text'] ?? ''));
            if ($text === '') {
                $errors->add('order', 'La boutique doit publier ses conditions de vente avant de recevoir des commandes.');
            } else {
                $termsHash = hash('sha256', $text);
                $request->session()->put('checkout_review', [
                    'key' => (string) Str::uuid(), 'tenant' => (string) tenant()->getTenantKey(),
                    'customer' => $request->attributes->get('checkout_customer')?->uuid, 'expires_at' => now()->addMinutes(20)->timestamp,
                    'contact' => $data, 'lines' => $basket['lines'], 'shipping' => $shippingFee,
                    'total' => $orderTotal, 'terms_hash' => $termsHash, 'notice_hash' => hash('sha256', CartCheckout::NOTICE),
                ]);
            }
        }
        $province = is_string($input['province_uuid'] ?? null) ? $input['province_uuid'] : null;

        return response()->view('storefront.checkout.prepare', [
            'basket' => $basket, 'profile' => $profiles->publicProfile(), 'options' => $options,
            'customer' => $request->attributes->get('checkout_customer'),
            'province' => $province, 'input' => array_map(fn ($value): string => is_string($value) ? $value : '', $input), 'errors' => $errors,
            'review' => $errors->isEmpty() ? $data : null, 'shippingFee' => $shippingFee, 'orderTotal' => $orderTotal,
            'termsHash' => $termsHash,
        ], $errors->isEmpty() ? 200 : 422)->header('Cache-Control', 'private, no-store');
    }

    public function submit(Request $request, CartCheckout $checkout)
    {
        $input = $request->validate(['accept_terms' => ['accepted'], 'acknowledge_notice' => ['accepted'], 'review_key' => ['required', 'uuid']]);
        $customer = $request->attributes->get('checkout_customer');
        $review = $request->session()->get('checkout_review');
        if (! is_array($review)
            || ($review['tenant'] ?? null) !== (string) tenant()->getTenantKey()
            || ($review['customer'] ?? null) !== $customer?->uuid || ($review['expires_at'] ?? 0) < now()->timestamp
            || ! is_string($review['key'] ?? null) || ! hash_equals($review['key'], $input['review_key'])) {
            throw ValidationException::withMessages(['order' => 'La préparation a expiré. Vérifiez à nouveau votre commande.']);
        }
        $checkout->submit($customer, $request->cookie(GuestCart::COOKIE), $review, true, true);
        $request->session()->forget('checkout_review');
        $message = 'Votre commande a été enregistrée. La boutique vous contactera pour la confirmer.';

        return $customer
            ? to_route('tenant.storefront.customer.orders')->with('status', $message)
            : to_route('tenant.storefront.cart')->with('cart_status', $message);
    }
}

<?php

namespace App\Http\Controllers\Storefront;

use App\Enums\VerificationStatusEnum;
use App\Http\Controllers\Controller;
use App\Models\Central\Domains\Domain;
use App\Models\Central\Shipping\PickupPoint;
use App\Services\Central\Geography\GeographyCatalog;
use App\Services\Central\Shipping\PickupPointCatalog;
use App\Services\Central\Users\PhoneNumberNormalizer;
use App\Services\Tenant\Orders\CartCheckout;
use App\Services\Tenant\Shipping\CustomerShippingRates;
use App\Services\Tenant\Shop\ShopProfileCatalog;
use App\Services\Tenant\Storefront\GuestCart;
use App\Services\Tenant\Storefront\LandingPageManager;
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

    public function show(Request $request, GuestCart $cart, ShopProfileCatalog $profiles, GeographyCatalog $geography,
        PickupPointCatalog $pickupPoints, CustomerShippingRates $shippingRates)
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
        $carriers = $shippingRates->enabledCarriers();
        $enabledUuids = array_column($carriers, 'uuid');
        $shopDeliveryAvailable = $shippingRates->shopDeliveryAvailable($province);

        return response()->view('storefront.checkout.prepare', [
            'basket' => $basket, 'profile' => $profiles->publicProfile(), 'options' => $options,
            'pickupPoints' => array_values(array_filter($pickupPoints->activeOptions(), fn (array $point): bool => in_array($point['carrier_uuid'], $enabledUuids, true))), 'carriers' => $carriers,
            'shopDeliveryAvailable' => $shopDeliveryAvailable,
            'carrierSnapshot' => null,
            'customer' => $customer, 'province' => $province, 'input' => [
                'first_name' => $customer?->first_name ?? '',
                'last_name' => $customer?->last_name ?? '',
                'phone' => $customer?->phone ?? '',
                'email' => $customer?->email ?? '',
                'delivery_mode' => '',
                'delivery_source' => $carriers === [] && $shopDeliveryAvailable ? 'shop' : 'carrier',
                'carrier_uuid' => '',
                'address' => '',
                'pickup_point_uuid' => '',
            ], 'review' => null, 'shippingFee' => null, 'orderTotal' => null, 'errors' => new MessageBag,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function review(Request $request, GuestCart $cart, ShopProfileCatalog $profiles,
        GeographyCatalog $geography, PhoneNumberNormalizer $phones, LandingPageManager $pages,
        PickupPointCatalog $pickupPoints, CustomerShippingRates $shippingRates)
    {
        $request->session()->forget('checkout_review');
        $basket = $this->cart($request, $cart);
        if (! $this->usable($basket)) {
            return to_route('tenant.storefront.cart')->with('cart_status', 'Vérifiez les articles du panier avant de continuer.');
        }
        $options = $geography->shopAddressOptions();
        $input = $request->only([
            'first_name', 'last_name', 'phone', 'email', 'province_uuid', 'municipality_uuid',
            'delivery_mode', 'delivery_source', 'carrier_uuid', 'address', 'pickup_point_uuid',
        ]);
        $input['delivery_source'] = $input['delivery_source'] ?? 'carrier';
        $validator = Validator::make($input, [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'province_uuid' => ['required', 'uuid'],
            'municipality_uuid' => ['required', 'uuid'],
            'delivery_mode' => ['required', 'integer', 'in:1,2'],
            'delivery_source' => ['required', 'in:carrier,shop'],
            'carrier_uuid' => ['nullable', 'required_if:delivery_source,carrier', 'uuid'],
            'address' => ['nullable', 'string', 'max:1000', 'required_if:delivery_mode,1'],
            'pickup_point_uuid' => ['nullable', 'uuid', 'required_if:delivery_mode,2'],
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
            if ((int) $data['delivery_mode'] === 1) {
                $data['address'] = trim((string) ($data['address'] ?? ''));
                $data['pickup_point_uuid'] = null;
                if ($data['address'] === '') {
                    $validator->errors()->add('address', 'Saisissez une adresse rÃ©elle pour la livraison Ã  domicile.');
                }
            } else {
                $data['address'] = null;
                if ($data['delivery_source'] === 'shop') {
                    $validator->errors()->add('delivery_mode', 'La livraison par la boutique est disponible à domicile uniquement.');
                } else {
                    $point = PickupPoint::with(['carrier', 'province', 'municipality'])
                        ->where('uuid', $data['pickup_point_uuid'])
                        ->where('is_carrier_active', true)
                        ->whereHas('carrier', fn ($query) => $query->active())
                        ->first();
                    if ($point === null || $point->province->uuid !== $data['province_uuid']
                        || ($point->municipality !== null && $point->municipality->uuid !== $data['municipality_uuid'])) {
                        $validator->errors()->add('pickup_point_uuid', 'Choisissez un bureau actif dans la zone sélectionnée.');
                    } elseif ($point->carrier->uuid !== $data['carrier_uuid']) {
                        $validator->errors()->add('pickup_point_uuid', 'Choisissez un bureau du transporteur sélectionné.');
                    }
                }
            }
            if (! $validator->errors()->has('carrier_uuid') && ! $validator->errors()->has('delivery_mode')) {
                try {
                    $data['carrier_snapshot'] = $shippingRates->checkoutSelection(
                        $data['delivery_source'], $data['carrier_uuid'] ?? null, $data['province_uuid'],
                        $data['municipality_uuid'], (int) $data['delivery_mode'],
                    );
                } catch (ValidationException $exception) {
                    $field = array_key_first($exception->errors()) ?? 'carrier_uuid';
                    $validator->errors()->add($field, $exception->errors()[$field][0] ?? 'Mode de livraison indisponible.');
                }
            }
        }
        $errors = $validator->errors();
        $shippingFee = null;
        $orderTotal = null;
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
                    'contact' => $data, 'lines' => $basket['lines'], 'shipping' => null,
                    'total' => null, 'terms_hash' => $termsHash, 'notice_hash' => hash('sha256', CartCheckout::NOTICE),
                ]);
            }
        }
        $province = is_string($input['province_uuid'] ?? null) ? $input['province_uuid'] : null;

        $carriers = $shippingRates->enabledCarriers();
        $enabledUuids = array_column($carriers, 'uuid');
        $shopDeliveryAvailable = $shippingRates->shopDeliveryAvailable($province);

        return response()->view('storefront.checkout.prepare', [
            'basket' => $basket, 'profile' => $profiles->publicProfile(), 'options' => $options,
            'pickupPoints' => array_values(array_filter($pickupPoints->activeOptions(), fn (array $point): bool => in_array($point['carrier_uuid'], $enabledUuids, true)
                && (! is_array($data) || ($data['carrier_uuid'] ?? null) === $point['carrier_uuid']))),
            'carriers' => $carriers,
            'shopDeliveryAvailable' => $shopDeliveryAvailable,
            'carrierSnapshot' => $errors->isEmpty() ? ($data['carrier_snapshot'] ?? null) : null,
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

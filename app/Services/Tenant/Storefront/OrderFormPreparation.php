<?php

namespace App\Services\Tenant\Storefront;

use App\Services\Central\Geography\GeographyCatalog;
use App\Services\Central\Users\PhoneNumberNormalizer;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Read-only preparation. Never expose validatePreview() as a public submission endpoint. */
final class OrderFormPreparation
{
    public const int MAX_LINES = 20;

    public const int MAX_QUANTITY = 2147483647;

    public function __construct(
        private readonly PublicCatalog $catalog,
        private readonly GeographyCatalog $geography,
        private readonly PhoneNumberNormalizer $phones,
    ) {}

    /** @return array<string, mixed> */
    public function definition(string $productUuid, string $currency, bool $includeStock = false): array
    {
        $product = $this->catalog->product($productUuid, $currency, $includeStock);

        return [
            'schema_version' => 1,
            'product_uuid' => $productUuid,
            'product' => $product,
            'geography' => $this->geography->shopAddressOptions(),
            'max_lines' => self::MAX_LINES,
            'max_quantity' => self::MAX_QUANTITY,
            'checkout_enabled' => false,
            'terms_required_for_future_checkout' => true,
        ];
    }

    /**
     * Internal preparation contract for isolated tests and future checkout integration.
     * No request, storage, logging, acceptance record, stock operation or order creation.
     * A quote is informational only, not a reservation or a contractual price.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validatePreview(string $productUuid, string $currency, array $input): array
    {
        abort_unless(tenancy()->initialized, 403);
        $data = Validator::make(['payload' => $input], [
            'payload' => ['required', 'array:last_name,first_name,phone,province_uuid,municipality_uuid,address,items'],
            'payload.last_name' => ['required', 'string', 'max:100'],
            'payload.first_name' => ['required', 'string', 'max:100'],
            'payload.phone' => ['required', 'string', 'max:255'],
            'payload.province_uuid' => ['required', 'uuid'],
            'payload.municipality_uuid' => ['required', 'uuid'],
            'payload.address' => ['nullable', 'string', 'max:1000'],
            'payload.items' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_LINES],
            'payload.items.*' => ['required', 'array:variant_uuid,quantity,customization'],
            'payload.items.*.variant_uuid' => ['required', 'uuid'],
            'payload.items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.self::MAX_QUANTITY],
            'payload.items.*.customization' => ['nullable', 'string', 'max:4000'],
        ])->validate()['payload'];

        foreach (['last_name', 'first_name'] as $field) {
            if (trim($data[$field]) === '') {
                throw ValidationException::withMessages([$field => 'Ce champ est obligatoire.']);
            }
        }
        $this->phones->normalize($data['phone'], 'DZ');
        if (! $this->geography->belongsTo($data['municipality_uuid'], $data['province_uuid'])) {
            throw ValidationException::withMessages(['municipality_uuid' => 'Sélectionnez une commune active de la wilaya choisie.']);
        }

        $product = $this->catalog->product($productUuid, $currency);
        $variants = collect($product['variants'])->keyBy('uuid');
        $lines = [];
        $subtotal = BigDecimal::zero();
        foreach ($data['items'] as $index => $item) {
            $variantUuid = $item['variant_uuid'];
            if (! $variants->has($variantUuid)) {
                throw ValidationException::withMessages(["items.$index.variant_uuid" => 'Variante indisponible pour ce produit.']);
            }
            $rawQuantity = $item['quantity'];
            if (! is_int($rawQuantity) && (! is_string($rawQuantity) || ! preg_match('/^[1-9][0-9]*$/D', $rawQuantity))) {
                throw ValidationException::withMessages(["items.$index.quantity" => 'La quantité doit être un entier positif.']);
            }
            $customization = trim($item['customization'] ?? '');
            if ($product['allows_customization'] && $customization === '') {
                throw ValidationException::withMessages(["items.$index.customization" => 'Les instructions de personnalisation sont obligatoires.']);
            }
            if (! $product['allows_customization'] && $customization !== '') {
                throw ValidationException::withMessages(["items.$index.customization" => 'Ce produit ne propose pas de personnalisation.']);
            }
            $quote = $this->catalog->quote($productUuid, $variantUuid, (int) $rawQuantity);
            $lines[] = $quote;
            $subtotal = $subtotal->plus(BigDecimal::of($quote['subtotal']));
        }

        // Deliberately return only commercial data. Do not retain or echo contact or customization text.
        return [
            'schema_version' => 1,
            'product_uuid' => $productUuid,
            'currency' => $currency,
            'items' => $lines,
            'subtotal' => (string) $subtotal->toScale(2),
            'checkout_enabled' => false,
            'terms_acceptance_recorded' => false,
        ];
    }
}

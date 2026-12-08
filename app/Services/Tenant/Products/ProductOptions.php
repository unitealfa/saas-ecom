<?php

namespace App\Services\Tenant\Products;

use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Users\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ProductOptions
{
    public function state(Product $product): string
    {
        return hash('sha256', json_encode([$product->getRawOriginal(),
            DB::connection('tenant')->table('product_options')->where('product_id', $product->id)->orderBy('id')->get()->toArray(),
            $product->variants()->withTrashed()->orderBy('uuid')->get()->map->getRawOriginal()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return ['expected_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'name' => ['required', 'string', 'max:255'], 'display_type' => ['required', 'integer', 'in:1,2,3'],
            'values' => ['required', 'array', 'list', 'min:1'], 'values.*' => ['required', 'array:name,code,color'],
            'values.*.name' => ['required', 'string', 'max:255'], 'values.*.code' => ['required', 'string', 'max:255'],
            'values.*.color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'variants' => ['required', 'array'], 'variants.*' => ['required', 'array'],
            'variants.*.*' => ['required', 'array:sku,price,cost'],
            'variants.*.*.sku' => ['required', 'string', 'max:255'],
            'variants.*.*.price' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
            'variants.*.*.cost' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2']];
    }

    /** @param array<string, mixed> $input */
    public function add(User $actor, string $uuid, array $input): void
    {
        abort_unless(tenancy()->initialized, 403);
        $data = Validator::make($input, self::rules())->validate();
        DB::connection('tenant')->transaction(function () use ($actor, $uuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('options', Product::class);
            $product = Product::where('uuid', $uuid)->lockForUpdate()->firstOrFail();
            $old = $product->variants()->where('is_active', true)->orderBy('uuid')->lockForUpdate()->get();
            if (! hash_equals($this->state($product), $data['expected_state'])) {
                throw ValidationException::withMessages(['expected_state' => 'Le produit ou ses variantes ont changé. Rechargez la page.']);
            }
            if ($old->isEmpty() || array_diff(array_keys($data['variants']), $old->pluck('uuid')->all()) || count($data['variants']) !== $old->count()) {
                throw ValidationException::withMessages(['variants' => 'Toutes les combinaisons courantes doivent être renseignées.']);
            }
            $db = DB::connection('tenant');
            $existingAxes = $db->table('product_options')->where('product_id', $product->id)->where('record_type', 1)->whereNull('deleted_at')->pluck('id')->sort()->values()->all();
            foreach ($old as $source) {
                $parts = $db->table('variant_option_values as composition')
                    ->join('product_options as value', 'value.id', '=', 'composition.value_id')
                    ->where('composition.variant_id', $source->id)->whereNull('value.deleted_at')
                    ->pluck('composition.option_id')->sort()->values()->all();
                if ($parts !== $existingAxes) {
                    throw ValidationException::withMessages(['variants' => 'Une variante courante possède une composition incomplète. Vérifiez le catalogue.']);
                }
            }
            $name = \Normalizer::normalize(trim($data['name']), \Normalizer::FORM_C);
            if ($db->table('product_options')->where('product_id', $product->id)->where('record_type', 1)->whereRaw('LOWER(TRIM(name)) = LOWER(TRIM(?))', [$name])->exists()) {
                throw ValidationException::withMessages(['name' => 'Cette option existe déjà pour le produit.']);
            }
            $axisUuid = (string) Str::uuid();
            $axis = $db->table('product_options')->insertGetId(['uuid' => $axisUuid, 'product_id' => $product->id,
                'record_type' => 1, 'name' => $name, 'display_type' => $data['display_type'], 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $values = [];
            foreach (array_values($data['values']) as $index => $value) {
                $valueName = \Normalizer::normalize(trim($value['name']), \Normalizer::FORM_C);
                $code = trim($value['code']);
                if ($code === '' || $valueName === '' || $db->table('product_options')->where('parent_id', $axis)
                    ->where(fn ($q) => $q->whereRaw('LOWER(TRIM(name)) = LOWER(TRIM(?))', [$valueName])->orWhere('identity_code', $code))->exists()) {
                    throw ValidationException::withMessages(['values' => 'Les noms et codes des valeurs doivent être renseignés et uniques.']);
                }
                $valueUuid = (string) Str::uuid();
                $id = $db->table('product_options')->insertGetId(['uuid' => $valueUuid, 'product_id' => $product->id, 'parent_id' => $axis,
                    'record_type' => 2, 'name' => $valueName, 'identity_code' => $code, 'color_hex' => $value['color'] ?? null,
                    'position' => $index, 'created_at' => now(), 'updated_at' => now()]);
                $values[] = ['id' => $id, 'uuid' => $valueUuid, 'name' => $valueName];
            }
            foreach ($old as $source) {
                $rows = $data['variants'][$source->uuid];
                if (array_keys($rows) !== array_keys($values)) {
                    throw ValidationException::withMessages(['variants' => 'Renseignez chaque nouvelle combinaison.']);
                }
                $composition = $db->table('variant_option_values')->where('variant_id', $source->id)->get();
                foreach ($values as $index => $value) {
                    $row = $rows[$index];
                    if (ProductVariant::withTrashed()->where('sku', $row['sku'])->exists()) {
                        throw ValidationException::withMessages(['variants' => 'Chaque variante doit avoir une référence SKU unique.']);
                    }
                    $pairs = [];
                    foreach ($composition as $part) {
                        $pairs[$db->table('product_options')->where('id', $part->option_id)->value('uuid')] = $db->table('product_options')->where('id', $part->value_id)->value('uuid');
                    }
                    $pairs[$axisUuid] = $value['uuid'];
                    $variant = new ProductVariant;
                    $variant->forceFill(['product_id' => $product->id, 'label' => Str::limit($source->label.' / '.$value['name'], 255, ''),
                        'sku' => $row['sku'], 'combination_signature' => ProductVariant::combinationSignature($pairs),
                        'sale_price' => $row['price'], 'unit_cost' => $row['cost'], 'physical_stock' => 0, 'reserved_stock' => 0,
                        'quarantine_stock' => 0, 'low_stock_threshold' => 0, 'is_active' => true, 'position' => $index])->save();
                    foreach ($composition as $part) {
                        $db->table('variant_option_values')->insert(['uuid' => (string) Str::uuid(), 'product_id' => $product->id, 'variant_id' => $variant->id,
                            'option_id' => $part->option_id, 'value_id' => $part->value_id, 'created_at' => now(), 'updated_at' => now()]);
                    }
                    $db->table('variant_option_values')->insert(['uuid' => (string) Str::uuid(), 'product_id' => $product->id, 'variant_id' => $variant->id,
                        'option_id' => $axis, 'value_id' => $value['id'], 'created_at' => now(), 'updated_at' => now()]);
                }
                $source->forceFill(['is_active' => false])->save();
            }
            activity()->causedBy($actor)->performedOn($product)->event('product_options_defined')->log('Option et variantes complètes créées.');
        }, 3);
    }
}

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
            'variants.*.*' => ['required', 'array:sku,price,cost,is_active'],
            'variants.*.*.sku' => ['required', 'string', 'max:255'],
            'variants.*.*.price' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
            'variants.*.*.cost' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
            'variants.*.*.is_active' => ['sometimes', 'boolean']];
    }

    /** @return array<string, mixed> */
    public static function updateRules(): array
    {
        return [
            'expected_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'axis_uuid' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:255'],
            'display_type' => ['required', 'integer', 'in:1,2,3'],
            'position' => ['required', 'integer', 'min:0'],
            'values' => ['required', 'array', 'list', 'min:1'],
            'values.*' => ['required', 'array:uuid,name,code,color'],
            'values.*.uuid' => ['nullable', 'uuid'],
            'values.*.name' => ['required', 'string', 'max:255'],
            'values.*.code' => ['required', 'string', 'max:255'],
            'values.*.color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'new_values' => ['sometimes', 'array', 'list'],
            'new_values.*' => ['required', 'array:name,code,color,variants'],
            'new_values.*.name' => ['required', 'string', 'max:255'],
            'new_values.*.code' => ['required', 'string', 'max:255'],
            'new_values.*.color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'new_values.*.variants' => ['required', 'array'],
            'new_values.*.variants.*' => ['required', 'array:sku,price,cost,is_active'],
            'new_values.*.variants.*.sku' => ['required', 'string', 'max:255'],
            'new_values.*.variants.*.price' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
            'new_values.*.variants.*.cost' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
            'new_values.*.variants.*.is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return list<array{uuid: string, label: string}> */
    public function extensionBases(Product $product, string $axisUuid): array
    {
        $db = DB::connection('tenant');
        $axis = $db->table('product_options')->where('product_id', $product->id)->where('uuid', $axisUuid)
            ->where('record_type', 1)->whereNull('deleted_at')->first(['id']);
        abort_unless($axis !== null, 404);

        $bases = [];
        $seen = [];
        foreach ($product->variants()->where('is_active', true)->orderBy('uuid')->get(['id', 'uuid']) as $variant) {
            $parts = $db->table('variant_option_values as composition')->join('product_options as axes', 'axes.id', '=', 'composition.option_id')
                ->join('product_options as option_values', 'option_values.id', '=', 'composition.value_id')
                ->where('composition.variant_id', $variant->id)->where('composition.product_id', $product->id)
                ->where('composition.option_id', '<>', $axis->id)->orderBy('composition.option_id')
                ->get(['composition.option_id', 'composition.value_id', 'axes.name as axis_name', 'option_values.name as value_name']);
            $key = hash('sha256', json_encode($parts->map(fn ($part): array => [(int) $part->option_id, (int) $part->value_id])->all(), JSON_THROW_ON_ERROR));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $label = $parts->map(fn ($part): string => $part->axis_name.': '.$part->value_name)->join(' / ');
            $bases[] = ['uuid' => $variant->uuid, 'label' => $label !== '' ? $label : 'Variante standard'];
        }

        return $bases;
    }

    /** @param array<string, mixed> $input */
    public function update(User $actor, string $productUuid, array $input): void
    {
        abort_unless(tenancy()->initialized, 403);
        $data = Validator::make($input, self::updateRules())->validate();

        DB::connection('tenant')->transaction(function () use ($actor, $productUuid, $data): void {
            $shop = Shop::where('singleton', 1)->lockForUpdate()->firstOrFail();
            abort_unless($shop->tenant_uuid === tenant()->uuid, 403);
            $actor = User::whereKey($actor->id)->where('uuid', $actor->uuid)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('options', Product::class);
            $product = Product::where('uuid', $productUuid)->lockForUpdate()->firstOrFail();
            if (! hash_equals($this->state($product), $data['expected_state'])) {
                throw ValidationException::withMessages(['expected_state' => 'Le produit ou ses variantes ont changé. Rechargez la page.']);
            }

            $db = DB::connection('tenant');
            $axis = $db->table('product_options')->where('product_id', $product->id)->where('uuid', $data['axis_uuid'])
                ->where('record_type', 1)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($axis === null) {
                throw ValidationException::withMessages(['axis_uuid' => 'Cette option n’existe plus. Rechargez la page.']);
            }
            $axisName = \Normalizer::normalize(trim($data['name']), \Normalizer::FORM_C);
            if ($db->table('product_options')->where('product_id', $product->id)->where('record_type', 1)
                ->where('id', '<>', $axis->id)->whereRaw('LOWER(TRIM(name)) = LOWER(TRIM(?))', [$axisName])->exists()) {
                throw ValidationException::withMessages(['name' => 'Cette option existe déjà pour le produit.']);
            }

            $activeVariants = $product->variants()->where('is_active', true)->orderBy('uuid')->lockForUpdate()->get();
            if ($activeVariants->isEmpty()) {
                throw ValidationException::withMessages(['variants' => 'Le produit doit conserver au moins une variante active.']);
            }
            $currentAxes = $db->table('product_options')->where('product_id', $product->id)->where('record_type', 1)
                ->whereNull('deleted_at')->pluck('id')->sort()->values()->all();
            $baseVariants = $this->extensionBases($product, (string) $data['axis_uuid']);
            $baseUuids = array_column($baseVariants, 'uuid');
            $kept = [];
            $removed = [];
            $submitted = [];
            foreach ($data['values'] as $index => $value) {
                $name = \Normalizer::normalize(trim($value['name']), \Normalizer::FORM_C);
                $code = trim($value['code']);
                if ($name === '' || $code === '' || isset($submitted[mb_strtolower($name)]) || isset($submitted['code:'.mb_strtolower($code)])) {
                    throw ValidationException::withMessages(['values' => 'Les valeurs doivent avoir des noms et codes non vides et uniques.']);
                }
                $submitted[mb_strtolower($name)] = true;
                $submitted['code:'.mb_strtolower($code)] = true;
                if (filled($value['uuid'] ?? null)) {
                    $row = $db->table('product_options')->where('product_id', $product->id)->where('parent_id', $axis->id)
                        ->where('uuid', $value['uuid'])->where('record_type', 2)->whereNull('deleted_at')->lockForUpdate()->first();
                    if ($row === null) {
                        throw ValidationException::withMessages(['values' => 'Une valeur a changé. Rechargez la page.']);
                    }
                    if ($db->table('product_options')->where('parent_id', $axis->id)->where('id', '<>', $row->id)
                        ->whereRaw('LOWER(TRIM(name)) = LOWER(TRIM(?))', [$name])->exists()) {
                        throw ValidationException::withMessages(['values' => 'Ce nom de valeur est déjà utilisé, y compris dans une valeur archivée.']);
                    }
                    $used = $db->table('variant_option_values as composition')->join('product_variants as variants', 'variants.id', '=', 'composition.variant_id')
                        ->where('composition.value_id', $row->id)->whereNotNull('variants.used_at')->exists();
                    if ($used && ($row->identity_code !== $code || $row->color_hex !== ($value['color'] ?? null))) {
                        throw ValidationException::withMessages(['values' => 'Le code et la couleur d’une valeur déjà vendue sont immuables.']);
                    }
                    $db->table('product_options')->where('id', $row->id)->update([
                        'name' => $name, 'identity_code' => $code, 'color_hex' => $value['color'] ?? null,
                        'position' => $index, 'updated_at' => now(),
                    ]);
                    $kept[] = (int) $row->id;
                } else {
                    $kept[] = $this->insertValue($product, (int) $axis->id, $name, $code, $value['color'] ?? null, $index);
                }
            }
            $existingValues = $db->table('product_options')->where('product_id', $product->id)->where('parent_id', $axis->id)
                ->where('record_type', 2)->whereNull('deleted_at')->lockForUpdate()->get(['id']);
            foreach ($existingValues as $existingValue) {
                if (! in_array((int) $existingValue->id, $kept, true)) {
                    $removed[] = (int) $existingValue->id;
                }
            }
            if ($kept === []) {
                throw ValidationException::withMessages(['values' => 'Conservez au moins une valeur active.']);
            }

            $db->table('product_options')->where('id', $axis->id)->update([
                'name' => $axisName, 'display_type' => $data['display_type'], 'position' => $data['position'], 'updated_at' => now(),
            ]);
            if ($removed !== []) {
                $db->table('product_variants')->whereIn('id', $db->table('variant_option_values')->whereIn('value_id', $removed)->select('variant_id'))
                    ->where('product_id', $product->id)->where('is_active', true)->update(['is_active' => false, 'updated_at' => now()]);
                $db->table('product_options')->whereIn('id', $removed)->update(['deleted_at' => now(), 'updated_at' => now()]);
            }

            $newValues = array_values(array_filter($data['values'], fn (array $value): bool => blank($value['uuid'] ?? null)));
            if ($newValues !== []) {
                throw ValidationException::withMessages(['values' => 'Les nouvelles valeurs doivent être ajoutées via le formulaire dédié.']);
            }
            foreach ($data['new_values'] ?? [] as $index => $value) {
                $name = \Normalizer::normalize(trim($value['name']), \Normalizer::FORM_C);
                $code = trim($value['code']);
                $valueId = $this->insertValue($product, (int) $axis->id, $name, $code, $value['color'] ?? null, count($kept) + $index);
                $rows = $value['variants'];
                if (array_diff(array_keys($rows), $baseUuids) !== [] || count($rows) !== count($baseUuids)) {
                    throw ValidationException::withMessages(['new_values' => 'Renseignez chaque combinaison de variantes courante.']);
                }
                foreach ($baseVariants as $base) {
                    $source = $activeVariants->firstWhere('uuid', $base['uuid']);
                    if ($source === null) {
                        throw ValidationException::withMessages(['new_values' => 'Les combinaisons du produit ont changé. Rechargez la page.']);
                    }
                    $composition = $db->table('variant_option_values')->where('variant_id', $source->id)->where('product_id', $product->id)
                        ->where('option_id', '<>', $axis->id)->get(['option_id', 'value_id']);
                    $parts = $db->table('variant_option_values')->where('variant_id', $source->id)->where('product_id', $product->id)->count();
                    if ($parts !== count($currentAxes) || $composition->count() !== count($currentAxes) - 1) {
                        throw ValidationException::withMessages(['new_values' => 'Une variante existante a une composition incomplète.']);
                    }
                    $row = $rows[$base['uuid']];
                    if (ProductVariant::withTrashed()->where('sku', $row['sku'])->exists()) {
                        throw ValidationException::withMessages(['new_values' => 'Chaque variante doit avoir un SKU unique.']);
                    }
                    $pairs = [];
                    $labelParts = ['Standard'];
                    $axisRows = $db->table('product_options')->whereIn('id', $currentAxes)->orderBy('position')->get(['id', 'uuid', 'name']);
                    foreach ($axisRows as $currentAxis) {
                        $selectedValueId = (int) $currentAxis->id === (int) $axis->id
                            ? $valueId : (int) $composition->firstWhere('option_id', $currentAxis->id)?->value_id;
                        $selectedValue = $db->table('product_options')->where('id', $selectedValueId)->first(['uuid', 'name']);
                        if ($selectedValue === null) {
                            throw ValidationException::withMessages(['new_values' => 'Une composition de variante est invalide.']);
                        }
                        $pairs[$currentAxis->uuid] = $selectedValue->uuid;
                        $labelParts[] = $selectedValue->name;
                    }
                    $signature = ProductVariant::combinationSignature($pairs);
                    if (ProductVariant::withTrashed()->where('product_id', $product->id)->where('combination_signature', $signature)->exists()) {
                        throw ValidationException::withMessages(['new_values' => 'Cette combinaison existe déjà dans l’historique du produit.']);
                    }
                    $variant = new ProductVariant;
                    $variant->forceFill([
                        'product_id' => $product->id, 'label' => Str::limit(implode(' / ', $labelParts), 255, ''),
                        'sku' => $row['sku'], 'combination_signature' => $signature,
                        'sale_price' => $row['price'], 'unit_cost' => $row['cost'], 'physical_stock' => 0,
                        'reserved_stock' => 0, 'quarantine_stock' => 0, 'low_stock_threshold' => 0,
                        'is_active' => (bool) ($row['is_active'] ?? true),
                        'position' => $index,
                    ])->save();
                    foreach ($axisRows as $currentAxis) {
                        $selectedValueId = (int) $currentAxis->id === (int) $axis->id
                            ? $valueId : (int) $composition->firstWhere('option_id', $currentAxis->id)?->value_id;
                        $db->table('variant_option_values')->insert([
                            'uuid' => (string) Str::uuid(), 'product_id' => $product->id, 'variant_id' => $variant->id,
                            'option_id' => $currentAxis->id, 'value_id' => $selectedValueId, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
            }
            if (! $product->variants()->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['values' => 'Le produit doit conserver au moins une variante active.']);
            }

            activity()->causedBy($actor)->performedOn($product)->event('product_options_updated')
                ->log('Options et valeurs du produit mises à jour. Les variantes historiques sont conservées.');
        }, 3);
    }

    private function insertValue(Product $product, int $axisId, string $name, string $code, ?string $color, int $position): int
    {
        $db = DB::connection('tenant');
        if ($name === '' || $code === '' || $db->table('product_options')->where('parent_id', $axisId)
            ->where(fn ($query) => $query->whereRaw('LOWER(TRIM(name)) = LOWER(TRIM(?))', [$name])->orWhere('identity_code', $code))->exists()) {
            throw ValidationException::withMessages(['values' => 'Le nom et le code doivent être renseignés et uniques.']);
        }

        return $db->table('product_options')->insertGetId([
            'uuid' => (string) Str::uuid(), 'product_id' => $product->id, 'parent_id' => $axisId,
            'record_type' => 2, 'name' => $name, 'identity_code' => $code, 'color_hex' => $color,
            'position' => $position, 'created_at' => now(), 'updated_at' => now(),
        ]);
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
            $hasSelectedCombination = false;
            foreach ($data['variants'] as $rows) {
                foreach ($rows as $row) {
                    $hasSelectedCombination = $hasSelectedCombination || (bool) ($row['is_active'] ?? true);
                }
            }
            if (! $hasSelectedCombination) {
                throw ValidationException::withMessages(['variants' => 'Sélectionnez au moins une combinaison disponible à la vente.']);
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
            $axisPosition = (int) ($db->table('product_options')->where('product_id', $product->id)->where('record_type', 1)->max('position') ?? -1) + 1;
            $axis = $db->table('product_options')->insertGetId(['uuid' => $axisUuid, 'product_id' => $product->id,
                'record_type' => 1, 'name' => $name, 'display_type' => $data['display_type'], 'position' => $axisPosition, 'created_at' => now(), 'updated_at' => now()]);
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
                        'quarantine_stock' => 0, 'low_stock_threshold' => 0,
                        'is_active' => (bool) ($row['is_active'] ?? true), 'position' => $index])->save();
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

<?php

namespace App\Console\Commands\Tenant;

use App\Enums\Central\Geography\GeoZoneTypeEnum;
use App\Models\Central\Geography\GeographicArea;
use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Shop\Shop;
use App\Services\Central\Tenants\LocalDemoRuntime;
use Brick\Math\BigDecimal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/** Local DEV fixtures only. No carrier calls, jobs, stock changes or real consent. */
final class SeedTransportTestOrdersCommand extends Command
{
    protected $signature = 'aydra:demo-orders
        {tenant? : UUID public de la boutique}
        {--apply : Insérer les commandes fictives dans cette boutique}';

    protected $description = 'Lister ou créer trois commandes fictives pour les tests transporteurs en DEV local';

    public function handle(): int
    {
        if (config('tenancy.isolation_mode') !== 'dev' || ! LocalDemoRuntime::verified()) {
            $this->error('Réservé au runtime Docker DEV local vérifié.');

            return self::FAILURE;
        }

        $uuid = $this->argument('tenant');
        if ($uuid === null) {
            if ($this->option('apply')) {
                $this->error('Indiquez explicitement l’UUID de la boutique.');

                return self::FAILURE;
            }
            $this->table(['UUID', 'Boutique'], Tenant::query()->orderBy('shop_name')
                ->get(['uuid', 'shop_name'])->map(fn ($tenant) => [$tenant->uuid, $tenant->shop_name])->all());

            return self::SUCCESS;
        }
        if (! Str::isUuid($uuid) || ! ($tenant = Tenant::where('uuid', $uuid)->first())) {
            $this->error('UUID de boutique inconnu ou invalide.');

            return self::FAILURE;
        }

        try {
            tenancy()->initialize($tenant);
            $shop = Shop::where('singleton', 1)->sole();
            if ($shop->tenant_uuid !== $tenant->uuid) {
                throw new LogicException('Identité du profil boutique non conforme.');
            }

            $db = DB::connection('tenant');
            $variants = $db->table('product_variants as v')->join('products as p', 'p.id', '=', 'v.product_id')
                ->where('v.is_active', true)->whereNull('v.deleted_at')->whereNull('p.deleted_at')
                ->orderBy('v.id')->limit(3)->get([
                    'v.id as variant_id', 'v.product_id', 'v.label', 'v.sku', 'v.sale_price',
                    'v.unit_cost', 'p.name',
                ]);
            if ($variants->isEmpty()) {
                throw new LogicException('Aucune variante active dans cette boutique.');
            }

            $provinces = GeographicArea::selectable()->where('type', GeoZoneTypeEnum::PROVINCE)
                ->whereHas('country', fn ($query) => $query->where('code', 'DZ'))->orderBy('code')->get();
            $zones = [];
            foreach ($provinces as $province) {
                $municipality = GeographicArea::selectable()->where('type', GeoZoneTypeEnum::MUNICIPALITY)
                    ->where('parent_id', $province->id)->orderBy('code')->first();
                if ($municipality !== null) {
                    $zones[] = [$province, $municipality];
                }
                if (count($zones) === 3) {
                    break;
                }
            }
            if (count($zones) < 3) {
                throw new LogicException('Trois wilayas algériennes avec communes sont nécessaires.');
            }

            $this->info('Boutique : '.$shop->shop_name);
            $this->line('Trois commandes fictives, sans envoi au transporteur.');
            if (! $this->option('apply')) {
                $this->comment('Aucune écriture. Ajoutez --apply pour créer les fixtures absentes.');

                return self::SUCCESS;
            }

            [$created, $skipped] = $db->transaction(function () use ($db, $tenant, $shop, $variants, $zones): array {
                $created = 0;
                $skipped = 0;
                $now = now();
                $snapshot = json_encode(['fixture' => true, 'purpose' => 'local-transport-test'], JSON_THROW_ON_ERROR);

                foreach ($zones as $index => [$province, $municipality]) {
                    $number = 'TEST-TRANSPORT-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT);
                    $key = 'local-transport-fixture-v1-'.$tenant->uuid.'-'.($index + 1);
                    $hash = hash('sha256', $key);
                    $existing = $db->table('orders')->where('number', $number)->lockForUpdate()->first();
                    if ($existing !== null) {
                        if ($existing->submission_key !== $key || ! hash_equals($existing->submission_hash, $hash)) {
                            throw new LogicException('Référence déjà utilisée : '.$number);
                        }
                        $skipped++;

                        continue;
                    }

                    $variant = $variants[$index % $variants->count()];
                    $quantity = $index + 1;
                    $subtotal = BigDecimal::of((string) $variant->sale_price)->multipliedBy($quantity);
                    $shipping = BigDecimal::of((string) (400 + 100 * $index));
                    $total = $subtotal->plus($shipping);
                    $orderId = $db->table('orders')->insertGetId([
                        'uuid' => (string) Str::uuid(), 'number' => $number,
                        'data_policy_version' => 'TEST-ONLY', 'data_notice_acknowledged_at' => $now,
                        'order_type' => 1, 'channel' => 1, 'commercial_status' => 1,
                        'submission_key' => $key, 'submission_hash' => $hash, 'lock_version' => 1,
                        'retention_hold' => false, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $revisionId = $db->table('order_revisions')->insertGetId([
                        'uuid' => (string) Str::uuid(), 'order_id' => $orderId, 'revision_number' => 1,
                        'province_uuid' => $province->uuid, 'municipality_uuid' => $municipality->uuid,
                        'currency' => $shop->currency, 'country_code' => 'DZ',
                        'legal_seller_snapshot' => $snapshot, 'shipping_tax_snapshot' => $snapshot,
                        'recipient_first_name' => 'Client', 'recipient_last_name' => 'Test '.($index + 1),
                        'phone' => '0000000000', 'address' => 'Adresse fictive de test',
                        'province_name' => $province->name_fr, 'municipality_name' => $municipality->name_fr,
                        'delivery_mode' => 1, 'catalog_subtotal' => (string) $subtotal,
                        'applied_subtotal' => (string) $subtotal, 'customer_shipping_fee' => (string) $shipping,
                        'shipping_discount' => 0, 'shipping_charge_bearer' => 1, 'merchant_shipping_amount' => 0,
                        'order_total' => (string) $total, 'amount_to_collect' => (string) $total,
                        'sales_terms_version' => 'TEST-ONLY', 'sales_terms_snapshot' => $snapshot, 'created_at' => $now,
                    ]);
                    $db->table('order_items')->insert([
                        'uuid' => (string) Str::uuid(), 'revision_id' => $revisionId,
                        'variant_id' => $variant->variant_id, 'product_id' => $variant->product_id,
                        'product_name' => $variant->name, 'variant_name' => $variant->label, 'sku' => $variant->sku,
                        'quantity' => $quantity, 'catalog_unit_price' => $variant->sale_price,
                        'applied_unit_price' => $variant->sale_price, 'is_price_overridden' => false,
                        'price_origin' => 1, 'unit_cost_snapshot' => $variant->unit_cost,
                        'line_total' => (string) $subtotal, 'tax_snapshot' => $snapshot, 'created_at' => $now,
                    ]);
                    $db->table('orders')->where('id', $orderId)->update(['current_revision_id' => $revisionId]);
                    $db->table('order_history')->insert([
                        'uuid' => (string) Str::uuid(), 'order_id' => $orderId, 'next_revision_id' => $revisionId,
                        'action' => 'fixture.created', 'new_status' => 1, 'correlation_id' => (string) Str::uuid(),
                        'origin' => 2, 'note' => 'Fixture DEV transport, sans consentement réel.', 'created_at' => $now,
                    ]);
                    $created++;
                }

                return [$created, $skipped];
            }, 3);

            $this->info("Créées : {$created}. Déjà présentes : {$skipped}.");

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('Fixtures non créées ou transaction annulée : '.$error->getMessage());

            return self::FAILURE;
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }
}

<?php

namespace Database\Seeders\Central;

use App\DTOs\Central\Tenants\TenantData;
use App\DTOs\Tenant\Shop\ShopSettings;
use App\Enums\Central\Geography\GeoZoneTypeEnum;
use App\Enums\Central\Subscriptions\StatusEnum as SubscriptionStatus;
use App\Enums\Central\Tenants\StatusEnum as TenantStatus;
use App\Enums\Central\Users\StatusEnum as UserStatus;
use App\Enums\Tenant\Products\PublicationStatusEnum;
use App\Enums\Tenant\Storefront\AppearanceState;
use App\Enums\Tenant\Storefront\ContentPageKindEnum;
use App\Enums\VerificationStatusEnum;
use App\Models\Central\Countries\Country;
use App\Models\Central\Domains\Domain;
use App\Models\Central\Features\Feature;
use App\Models\Central\Geography\GeographicArea;
use App\Models\Central\Subscriptions\Subscription;
use App\Models\Central\Tenants\Tenant;
use App\Models\Central\Users\User;
use App\Models\Tenant\Audit\Activity;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductPromotion;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Shop\ShopAddress;
use App\Models\Tenant\Shop\ShopSocialLink;
use App\Models\Tenant\Storefront\Appearance;
use App\Models\Tenant\Storefront\ContentPage;
use App\Models\Tenant\Users\User as TenantUser;
use App\Services\Central\Authorization\CentralUserAccess;
use App\Services\Central\Plans\FreePlanCatalog;
use App\Services\Central\Subscriptions\DefaultSubscription;
use App\Services\Central\Tenants\DemoDeliveryIsolation;
use App\Services\Central\Plans\LocalDemoLandingPlan;
use App\Services\Central\Tenants\TenantCreator;
use App\Services\Tenant\Auth\OwnerLoginService;
use App\Services\Tenant\Authorization\TenantAccess;
use App\Services\Tenant\Authorization\TenantQuotaService;
use App\Services\Tenant\Catalog\CategoryCreator;
use App\Services\Tenant\Products\ProductCreator;
use App\Services\Tenant\Products\ProductEditor;
use App\Services\Tenant\Products\ProductImageService;
use App\Services\Tenant\Products\ProductOptions;
use App\Services\Tenant\Products\ProductPromotionManager;
use App\Services\Tenant\Products\ProductPublication;
use App\Services\Tenant\Shop\ShopAddressService;
use App\Services\Tenant\Shop\ShopProfileService;
use App\Services\Tenant\Shop\ShopSocialLinkService;
use App\Services\Tenant\Stock\StockManager;
use App\Services\Tenant\Storefront\AppearancePublicationService;
use App\Services\Tenant\Storefront\AppearanceService;
use App\Services\Tenant\Storefront\LandingPageManager;
use App\Services\Tenant\Storefront\LandingPageTemplates;
use App\Services\Tenant\Storefront\TemplateRegistry;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Local lifecycle fixtures; dedicated DEV/STABLE launcher paths only, never A7 or DatabaseSeeder.
 *
 * @phpstan-type DemoShop array{name: string, slug: string, key: string, province: string, commune: string, city: string, postal_code: string, lat: string, lon: string, phone: string, whatsapp: string, email: string, header: string, footer: string, home: string, category: string, description: string, about: string, categories: array<string, list<string>>, networks: array<string, string>}
 * @phpstan-type DemoGeography array{province_uuid: string, municipality_uuid: string, postal_code: string}
 */
final class LocalStorefrontDemoSeeder extends Seeder
{
    private const string OWNER_UUID = 'b8d2d152-f6c5-4b9b-88de-17677e295d2a';

    private const string RESTORABLE_EMAIL_HASH = 'c87a2174ede5d4bd85c5534e8299b1f3dc84c7f66a04550fd7ce4f7f80738572';

    private const string OWNER_RESTORED = 'local_storefront_demo_owner_restored';

    private const string DONE = 'local_storefront_demo_v1_completed';

    private const string LANDING_DONE = 'local_storefront_demo_landing_pages_v1_completed';

    private const string CATALOG_DONE = 'local_storefront_demo_catalog_v2_completed';

    private const string CATALOG_ENRICHED = 'local_storefront_demo_catalog_v3_stock_customization_completed';

    private const array ATLAS_INITIAL_STOCK = [
        'demo-t-shirt-atlas' => ['Standard' => 50],
        'demo-chemise-en-lin' => ['Standard / Bleu' => 20, 'Standard / Rouge' => 15],
        'demo-sweat-confort' => ['Standard / S' => 5, 'Standard / M' => 20, 'Standard / L' => 10, 'Standard / XL' => 0],
        'demo-coussin-decoratif' => [
            'Standard / Beige / S' => 10, 'Standard / Beige / M' => 5,
            'Standard / Noir / S' => 8, 'Standard / Noir / M' => 0,
        ],
        'demo-lampe-de-table' => ['Standard' => 15],
        'demo-vase-ceramique' => ['Standard' => 10],
        'demo-sac-quotidien' => ['Standard' => 30],
        'demo-pochette-textile' => ['Standard' => 25],
        'demo-montre-demo' => ['Standard' => 0],
    ];

    private const array REQUIRED_OPTION_VALUES = [
        'demo-atlas' => ['demo-sweat-confort' => ['Taille' => ['xl']]],
        'demo-nova' => ['demo-chargeur-usb' => ['Puissance' => ['45w', '65w', '120w']]],
    ];

    private const array QUOTAS = [
        Feature::SHOPS_CODE => 2, Feature::PRODUCTS_CODE => 30,
        Feature::TEAM_CUSTOM_ROLES_CODE => 3, Feature::TEAM_MEMBERS_CODE => 2,
        Feature::CART_LIFETIME_CODE => 30, Feature::DOMAINS_CODE => 2,
    ];

    private const array SHOPS = [
        [
            'name' => 'Atelier Atlas', 'slug' => 'demo-atlas',
            'key' => '829911e2-f819-43f3-8254-b53a740bf4ad',
            'province' => '16', 'commune' => 'alger-centre', 'city' => 'Alger-Centre', 'postal_code' => '16000',
            'lat' => '36.7765000', 'lon' => '3.0588000', 'phone' => '+12025550101', 'whatsapp' => '+12025550102',
            'email' => 'atlas@example.test', 'header' => 'classic', 'footer' => 'contrast', 'home' => 'editorial', 'category' => 'classic',
            'description' => 'Mode, maison et accessoires — catalogue fictif pour la démonstration AYDRA.',
            'about' => 'Atelier Atlas est une boutique de démonstration. Les produits, tarifs et coordonnées illustrent les parcours de la plateforme et ne constituent pas une offre commerciale.',
            'categories' => [
                'Mode' => ['T-shirt Atlas', 'Chemise en lin', 'Sweat confort'],
                'Maison' => ['Coussin décoratif', 'Lampe de table', 'Vase céramique'],
                'Accessoires' => ['Sac quotidien', 'Pochette textile', 'Montre démo'],
            ],
            'networks' => ['Facebook' => 'https://www.facebook.com/', 'Instagram' => 'https://www.instagram.com/', 'TikTok' => 'https://www.tiktok.com/', 'YouTube' => 'https://www.youtube.com/'],
        ],
        [
            'name' => 'Nova Tech', 'slug' => 'demo-nova',
            'key' => 'c65d189e-99c8-4ec3-9c27-43a862d1c3df',
            'province' => '31', 'commune' => 'oran', 'city' => 'Oran', 'postal_code' => '31000',
            'lat' => '35.6971000', 'lon' => '-0.6308000', 'phone' => '+12025550103', 'whatsapp' => '+12025550104',
            'email' => 'nova@example.test', 'header' => 'contrast', 'footer' => 'editorial', 'home' => 'minimal', 'category' => 'contrast',
            'description' => 'Électronique, bureau et objets connectés — catalogue fictif pour la démonstration AYDRA.',
            'about' => 'Nova Tech est une boutique de démonstration indépendante. Les fiches et images sont conçues uniquement pour tester la vitrine, le catalogue et les modèles.',
            'categories' => [
                'Informatique' => ['Clavier compact', 'Souris sans fil', 'Support ordinateur'],
                'Audio' => ['Casque stéréo', 'Enceinte portable', 'Écouteurs filaires'],
                'Mobilité' => ['Chargeur USB', 'Câble de charge', 'Support téléphone'],
            ],
            'networks' => ['Instagram' => 'https://www.instagram.com/', 'LinkedIn' => 'https://www.linkedin.com/', 'YouTube' => 'https://www.youtube.com/', 'Telegram' => 'https://telegram.org/'],
        ],
    ];

    public function run(): void
    {
        DemoDeliveryIsolation::run(fn () => $this->runDemo());
    }

    private function runDemo(): void
    {
        $central = DB::connection(config('tenancy.database.central_connection'));
        $mode = getenv('AYDRA_DEMO_MODE');
        $devMode = $mode === false || $mode === '' || in_array($mode, ['probe', 'auto'], true);
        $stableMode = in_array($mode, ['stable-local-probe', 'stable-local-auto'], true);
        $stableUrl = parse_url((string) config('app.url'));
        $stableRelease = getenv('AYDRA_STABLE_LOCAL_RELEASE_SHA');
        $stableRuntimeVerified = $stableMode
            && app()->environment('local')
            && config('tenancy.isolation_mode') === 'stable'
            && is_array($stableUrl)
            && ($stableUrl['scheme'] ?? null) === 'http'
            && ($stableUrl['host'] ?? null) === 'aydra.localhost'
            && ! (isset($stableUrl['user']) || isset($stableUrl['pass']) || isset($stableUrl['path'])
                || isset($stableUrl['query']) || isset($stableUrl['fragment']))
            && config('tenancy.saas_base_domain') === 'aydra.localhost'
            && $central->getDriverName() === 'mysql'
            && $central->getConfig('host') === 'mysql'
            && $central->getConfig('username') === 'aydra_stable_provisioning'
            && $central->getDatabaseName() === 'aydra'
            && is_string($stableRelease)
            && preg_match('/\A[a-f0-9]{40}\z/D', $stableRelease) === 1;
        $devRuntimeVerified = $devMode
            && config('tenancy.isolation_mode') === 'dev'
            && config('app.url') === 'http://aydra-dev.localhost:8080'
            && config('tenancy.saas_base_domain') === 'aydra-dev.localhost'
            && $central->getDriverName() === 'mysql'
            && $central->getConfig('host') === 'mysql'
            && $central->getConfig('username') === 'aydra_dev_provisioning'
            && $central->getDatabaseName() === 'aydra';
        if (! app()->runningInConsole() || ! app()->environment('local') || tenancy()->initialized
            || (! $devRuntimeVerified && ! $stableRuntimeVerified)
            || config('mail.default') !== 'array' || $this->command === null || $central->transactionLevel() !== 0) {
            throw new LogicException('Seeder réservé au cycle DEV local ou au cycle STABLE local vérifié, avec connexion provisioning et mail array.');
        }
        $automatic = in_array($mode, ['probe', 'auto', 'stable-local-probe', 'stable-local-auto'], true);
        $passwordHash = null;
        if ($automatic) {
            $raw = stream_get_contents(STDIN, 4097);
            if (! is_string($raw) || strlen($raw) > 4096) {
                throw new LogicException('Configuration de démonstration invalide.');
            }
            $credentials = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (! is_array($credentials) || count($credentials) !== 2
                || ! is_string($credentials['email'] ?? null) || ! is_string($credentials['password_hash'] ?? null)
                || ! preg_match('/^\$2y\$12\$[.\/A-Za-z0-9]{53}$/D', $credentials['password_hash'])) {
                throw new LogicException('Configuration de démonstration invalide.');
            }
            $email = Str::lower(trim($credentials['email']));
            $passwordHash = $credentials['password_hash'];
            unset($credentials, $raw);
        } else {
            if ($mode !== false && $mode !== '') {
                throw new LogicException('Mode de démonstration inconnu.');
            }
            if (! $this->command->confirm('Créer ou compléter uniquement les deux boutiques de démonstration locales ?')) {
                $this->command->info('Annulé. Aucune donnée modifiée.');

                return;
            }
            $email = Str::lower(trim((string) $this->command->ask('E-mail du propriétaire de démonstration')));
        }
        Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:254']])->validate();
        $this->assertDefaultPlanReady();
        // The probe is read-only and avoids rebuilding or writing on ordinary startups.
        if (in_array($mode, ['probe', 'stable-local-probe'], true)) {
            $emailOwner = User::withTrashed()->where('email', $email)->first();
            $reserved = User::withTrashed()->where('uuid', self::OWNER_UUID)->first();
            if ($emailOwner !== null && $emailOwner->trashed()) {
                $this->command->info($this->restorableOwner($emailOwner) ? '[INFO] DEMO_PENDING' : '[SKIP] DEMO_ACCOUNT_ARCHIVED');

                return;
            }
            if ($reserved !== null && $reserved->email !== $email) {
                $this->command->info('[SKIP] DEMO_ACCOUNT_CONFLICT');

                return;
            }
            $owner = $emailOwner;
            if ($owner !== null && ! $this->eligibleOwner($owner)) {
                $this->command->info('[SKIP] DEMO_ACCOUNT_CONFLICT');

                return;
            }
            if ($owner !== null && $this->completed($owner) && ! $this->needsDefault($owner)
                && $this->catalogsCompleted($owner) && $this->atlasCatalogEnriched($owner)
                && $this->landingPagesCompleted($owner)) {
                $this->assertReady($owner);
                $this->command->info('[PASS] DEMO_ALREADY_INITIALIZED');
            } else {
                $this->command->info('[INFO] DEMO_PENDING');
            }

            return;
        }
        $lock = 'aydra:demo:storefront:v1';
        if ((int) $central->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$lock])->acquired !== 1) {
            throw new LogicException('Un autre seeder de démonstration est actif.');
        }
        $files = [];
        try {
            // The central completion receipt prevents automatic restoration of deliberately edited or archived demo data.
            $existingOwner = User::withTrashed()->where('email', $email)->first();
            if ($automatic && $existingOwner !== null && $this->eligibleOwner($existingOwner)
                && $this->completed($existingOwner) && ! $this->needsDefault($existingOwner)
                && $this->catalogsCompleted($existingOwner) && $this->atlasCatalogEnriched($existingOwner)
                && $this->landingPagesCompleted($existingOwner)) {
                $this->assertReady($existingOwner);
                $this->command->info('[PASS] DEMO_ALREADY_INITIALIZED');

                return;
            }
            // Local lifecycle only: register missing feature definitions, without changing public plans.
            app(LandingPageQuotaFeatureSeeder::class)->run();
            // Validate references before creating a user or a shop.
            $country = Country::where('code', 'DZ')->where('is_active', true)->sole();
            $registry = app(TemplateRegistry::class);
            $geo = [];
            foreach (self::SHOPS as $spec) {
                $geo[$spec['slug']] = $this->geography($country->id, $spec);
                foreach (['header', 'footer', 'home', 'category'] as $family) {
                    $registry->resolve($family, $spec[$family]);
                }
            }
            $features = Feature::whereIn('code', array_keys(self::QUOTAS))->where('is_active', true)->get()->keyBy('code');
            if ($features->count() !== count(self::QUOTAS)) {
                throw new LogicException('Référentiel des fonctionnalités incomplet. Terminer d’abord l’installation DEV normale.');
            }
            $emailOwner = User::withTrashed()->where('email', $email)->first();
            $reserved = User::withTrashed()->where('uuid', self::OWNER_UUID)->first();
            if (($reserved !== null && $reserved->email !== $email) || ($emailOwner !== null && $emailOwner->trashed() && ! $this->restorableOwner($emailOwner))) {
                throw new LogicException('Compte existant non reconnu ou adresse différente. Aucun mot de passe ni droit réinitialisé.');
            }
            $owner = $emailOwner;
            $this->assertShopReservations($owner);
            if ($owner !== null && $owner->trashed()) {
                $owner = $this->restoreDemoOwner($owner);
            }
            if ($owner === null) {
                $root = User::where('status', UserStatus::ACTIVE)->whereHas('roles', fn ($query) => $query->where('name', 'root')->where('guard_name', 'central')->where('is_super_admin', true))->get()
                    ->first(fn (User $user): bool => app(CentralUserAccess::class)->isSuperAdmin($user));
                if (! $root instanceof User) {
                    throw new LogicException('Administrateur initial DEV absent. Terminer l’installation normale.');
                }
                if (! $automatic) {
                    $password = $this->command->secret('Mot de passe initial du propriétaire (saisir le mot de passe choisi)');
                    $confirmation = $this->command->secret('Confirmer le mot de passe');
                    if (! is_string($password) || strlen($password) < 16 || strlen($password) > 72 || $password !== $confirmation) {
                        throw new LogicException('Mot de passe invalide ou confirmation différente.');
                    }
                    $passwordHash = Hash::make($password);
                    unset($password, $confirmation);
                }
                $owner = $central->transaction(function () use ($email, $passwordHash, $country, $root): User {
                    $user = new User;
                    $user->forceFill([
                        'uuid' => self::OWNER_UUID, 'first_name' => 'Samir', 'last_name' => 'Démo Aydra',
                        'email' => $email, 'password' => $passwordHash, 'country_id' => $country->id,
                        'locale' => 'fr', 'status' => UserStatus::ACTIVE, 'email_verified_at' => now(),
                        'legal_profile_version' => 1, 'legal_verification_status' => VerificationStatusEnum::VERIFIED,
                        'legal_verified_at' => now(), 'legal_verified_by_id' => $root->id,
                    ])->save();
                    app(DefaultSubscription::class)->ensure($user, $root);
                    activity('central')->performedOn($user)->event('local_storefront_demo_created')->log('Compte fictif créé pour la démonstration DEV.');

                    return $user;
                });
                unset($passwordHash);
                $this->command->info('Propriétaire de démonstration créé.');
            }
            if (! $this->eligibleOwner($owner)) {
                throw new LogicException('Le propriétaire de démonstration a changé de statut. Aucun droit restauré.');
            }
            $defaults = app(DefaultSubscription::class);
            $current = $defaults->ensure($owner);
            $defaultPlan = app(FreePlanCatalog::class)->current();
            if ($current->status === SubscriptionStatus::TRIAL && $current->agreed_amount === '0.00'
                && $current->operation_key === 'local-storefront-demo:'.$owner->uuid && $current->plan_id !== $defaultPlan->id) {
                $defaults->switchToDefault($owner, $current, $current->transitionState(), $defaultPlan->uuid,
                    $defaultPlan->compositionState($defaultPlan->features()->get()));
            }
            // Preserve the previous free subscription in history and use a private demo offer only.
            app(LocalDemoLandingPlan::class)->ensure($owner);
            $this->assertSubscription($owner);
            $files = $this->images();
            $creator = app(TenantCreator::class);
            foreach (self::SHOPS as $index => $spec) {
                $tenant = Tenant::withTrashed()->where('creation_key', $spec['key'])->first();
                if ($tenant === null) {
                    $data = new TenantData($spec['name'], $spec['slug'], $spec['key'], ShopSettings::fromArray());
                    $tenant = $index === 0 && ! $owner->tenants()->exists()
                        ? $creator->createFirst($owner, $data) : $creator->createOwned($owner, $data);
                    $this->command->info('Provisionnement demandé : '.$spec['slug']);
                }
                $tenant = $this->waitForShop($tenant, $owner, $spec);
                $tenant->run(function () use ($owner, $tenant, $spec, $geo, $files, $index): void {
                    $this->populate($owner, $tenant, $spec, $geo[$spec['slug']], $files, $index);
                });
            }
            $this->assertReady($owner);
            if (! $this->completed($owner)) {
                activity('central')->performedOn($owner)->event(self::DONE)
                    ->log('Les deux boutiques de démonstration DEV ont été initialisées.');
            }
            $this->command->info('[PASS] DEMO_STORE_FRONT_COMPLETED');
            foreach (self::SHOPS as $spec) {
                $baseUrl = (string) config('app.url');
                $this->command->info(str_replace('://', '://'.$spec['slug'].'.', $baseUrl));
            }
            $this->command->info('Connexion propriétaire via '.rtrim((string) config('app.url'), '/').'/login');
        } finally {
            tenancy()->end();
            foreach ($files as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            $central->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lock]);
        }
    }

    /** The demo requires the historical free-plan grants, not optional landing entitlements. */
    private function assertDefaultPlanReady(): void
    {
        $defaultPlan = app(FreePlanCatalog::class)->current();
        $activeFeatures = Feature::where('is_active', true)
            ->whereNotIn('code', [Feature::LANDING_PAGES_CODE, Feature::LANDING_PAGE_URLS_CODE, Feature::LANDING_PAGES_PER_PRODUCT_CODE])
            ->pluck('id');
        $grants = $defaultPlan->features()->where('is_active', true)->where(function ($query): void {
            $shops = Feature::where('code', Feature::SHOPS_CODE)->sole()->id;
            $query->where(fn ($q) => $q->where('feature_id', $shops)->where('limit', 2))
                ->orWhere(fn ($q) => $q->where('feature_id', '!=', $shops)->whereNull('limit'));
        })->pluck('feature_id');
        if ($defaultPlan->code !== 'free' || $defaultPlan->name !== 'Gratuit complet'
            || ! $defaultPlan->is_default || $defaultPlan->monthly_price !== '0.00' || $defaultPlan->annual_price !== '0.00'
            || $activeFeatures->diff($grants)->isNotEmpty()) {
            throw new LogicException('Le plan Gratuit complet doit être préparé avant la démonstration.');
        }
    }

    private function completed(User $owner): bool
    {
        return \App\Models\Central\Audit\Activity::forSubject($owner)->where('event', self::DONE)->exists();
    }

    /** @param DemoShop $spec */
    private function landingPages(TenantUser $actor, array $spec): void
    {
        if (! TenantAccess::allows($actor, 'shop.storefront.content.update')
            || ! TenantAccess::allows($actor, 'shop.storefront.publish')) {
            throw new LogicException('Compte de démonstration sans droits de gestion ou publication.');
        }
        $pageLimit = app(TenantQuotaService::class)->limit(Feature::LANDING_PAGES_CODE);
        $urlLimit = app(TenantQuotaService::class)->limit(Feature::LANDING_PAGE_URLS_CODE);
        if (($pageLimit !== null && $pageLimit < 3) || ($urlLimit !== null && $urlLimit < 2)) {
            throw new LogicException('Quotas de Landing Pages de démonstration insuffisants.');
        }
        $shop = app(ShopProfileService::class)->shop();
        if (Activity::forSubject($shop)->where('event', self::LANDING_DONE)->exists()) {
            return; // Never republish, restore or overwrite a page edited by the merchant.
        }

        // Keep each fixture's role stable across runs; all new pages are in one tenant transaction.
        DB::connection('tenant')->transaction(function () use ($actor, $spec, $shop, $pageLimit): void {
            $productSlugs = $spec['slug'] === 'demo-atlas'
                ? ['demo-lampe-de-table', 'demo-t-shirt-atlas', 'demo-pochette-textile', 'demo-sweat-confort']
                : ['demo-souris-sans-fil', 'demo-clavier-compact', 'demo-chargeur-usb', 'demo-casque-stereo'];
            $templates = app(LandingPageTemplates::class)->all();
            $manager = app(LandingPageManager::class);
            foreach ($productSlugs as $index => $slug) {
                $product = Product::where('slug', $slug)->where('status', PublicationStatusEnum::PUBLISHED->value)
                    ->whereNull('quota_disabled_at')->whereHas('variants', fn ($query) => $query->where('is_active', true))->first();
                if ($product === null || ContentPage::withTrashed()->where('page_kind', ContentPageKindEnum::SALES->value)
                    ->where('product_id', $product->id)->exists()) {
                    continue; // existing manual or archived page always wins
                }
                $used = ContentPage::where('page_kind', ContentPageKindEnum::SALES->value)->count();
                if ($pageLimit !== null && $used >= $pageLimit) {
                    break;
                }
                $templateKey = ['product', 'classic', 'product', 'editorial'][$index];
                $template = $templates[$templateKey];
                $page = $manager->create($actor, [
                    'product_uuid' => $product->uuid,
                    'slug' => $slug.'-page',
                    'title' => 'Présentation — '.$product->name,
                    'meta_title' => $product->name,
                    'meta_description' => 'Découvrez '.$product->name.' dans la boutique de démonstration AYDRA.',
                    'indexable' => false,
                    'content' => ['template' => $templateKey, 'html' => $template['html'], 'css' => $template['css']],
                ]);
                if ($index === 0) {
                    $manager->archive($actor, $page->uuid, $page->version);
                } elseif (in_array($index, [1, 2], true)) {
                    $page = $manager->publish($actor, $page->uuid, $page->version, true);
                    $manager->addUrl($actor, $page->uuid, $page->version, $slug.'-offre');
                }
            }
            if ($this->landingPagesReady($spec) !== true) {
                throw new LogicException('Scénarios Landing Pages incomplets : données existantes et quotas conservés.');
            }
            activity()->causedBy($actor)->performedOn($shop)->event(self::LANDING_DONE)
                ->log('Landing Pages de démonstration initialisées sans modifier les pages existantes.');
        }, 3);
    }

    private function catalogsCompleted(User $owner): bool
    {
        foreach (self::SHOPS as $spec) {
            $tenant = Tenant::where('user_id', $owner->id)->where('creation_key', $spec['key'])->first();
            if ($tenant === null) {
                return false;
            }
            $complete = $tenant->run(fn (): bool => $this->catalogCompleted($spec));
            if (! $complete) {
                return false;
            }
        }

        return true;
    }

    /** @param DemoShop $spec */
    private function catalogCompleted(array $spec): bool
    {
        if (! Activity::forSubject(app(ShopProfileService::class)->shop())->where('event', self::CATALOG_DONE)->exists()) {
            return false;
        }
        foreach (self::REQUIRED_OPTION_VALUES[$spec['slug']] ?? [] as $productSlug => $requiredAxes) {
            $product = Product::where('slug', $productSlug)->first();
            if ($product === null) {
                return false;
            }
            foreach ($requiredAxes as $axisName => $codes) {
                $axis = DB::connection('tenant')->table('product_options')->where('product_id', $product->id)
                    ->where('record_type', 1)->where('name', $axisName)->whereNull('deleted_at')->first(['id']);
                if ($axis === null) {
                    return false;
                }
                foreach ($codes as $code) {
                    $value = DB::connection('tenant')->table('product_options')->where('product_id', $product->id)
                        ->where('parent_id', $axis->id)->where('record_type', 2)->where('identity_code', $code)
                        ->whereNull('deleted_at')->first(['id']);
                    if ($value === null || ! DB::connection('tenant')->table('variant_option_values as composition')
                        ->join('product_variants as variants', 'variants.id', '=', 'composition.variant_id')
                        ->where('composition.product_id', $product->id)->where('composition.value_id', $value->id)
                        ->where('variants.is_active', true)->exists()) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private function atlasCatalogEnriched(User $owner): bool
    {
        $spec = self::SHOPS[0];
        $tenant = Tenant::where('user_id', $owner->id)->where('creation_key', $spec['key'])->where('slug', $spec['slug'])->first();
        if ($tenant === null) {
            return false;
        }

        return $tenant->run(fn (): bool => Activity::forSubject(app(ShopProfileService::class)->shop())
            ->where('event', self::CATALOG_ENRICHED)->exists());
    }

    private function landingPagesCompleted(User $owner): bool
    {
        foreach (self::SHOPS as $spec) {
            $tenant = Tenant::where('user_id', $owner->id)->where('creation_key', $spec['key'])->first();
            if ($tenant === null) {
                return false;
            }
            $completed = $tenant->run(function () use ($spec): bool {
                $shop = app(ShopProfileService::class)->shop();
                try {
                    $pageLimit = app(TenantQuotaService::class)->limit(Feature::LANDING_PAGES_CODE);
                    $urlLimit = app(TenantQuotaService::class)->limit(Feature::LANDING_PAGE_URLS_CODE);
                } catch (ValidationException) {
                    return false;
                }
                return ($pageLimit === null || $pageLimit >= 3) && ($urlLimit === null || $urlLimit >= 2)
                    && Activity::forSubject($shop)->where('event', self::LANDING_DONE)->exists();
            });
            if (! $completed) {
                return false;
            }
        }

        return true;
    }

    /** @param DemoShop $spec */
    private function landingPagesReady(array $spec): ?bool
    {
        try {
            $pageLimit = app(TenantQuotaService::class)->limit(Feature::LANDING_PAGES_CODE);
            $urlLimit = app(TenantQuotaService::class)->limit(Feature::LANDING_PAGE_URLS_CODE);
        } catch (ValidationException) {
            return null;
        }
        if ($pageLimit === 0 || $urlLimit === 0) {
            return null;
        }

        $productSlugs = $spec['slug'] === 'demo-atlas'
            ? ['demo-lampe-de-table', 'demo-t-shirt-atlas', 'demo-pochette-textile', 'demo-sweat-confort']
            : ['demo-souris-sans-fil', 'demo-clavier-compact', 'demo-chargeur-usb', 'demo-casque-stereo'];
        $productIds = Product::whereIn('slug', $productSlugs)->pluck('id');
        $pages = ContentPage::withTrashed()->where('page_kind', ContentPageKindEnum::SALES->value)
            ->whereIn('product_id', $productIds)->get();
        $activePages = $pages->reject(fn (ContentPage $page): bool => $page->trashed());
        $published = $activePages->first(fn (ContentPage $page): bool => $page->is_published && $page->published_at !== null);
        $expectedActive = $pageLimit === null ? 3 : min(3, $pageLimit);
        $expectedUrls = $urlLimit === null || $urlLimit >= 2;
        $expectedDraft = $pageLimit === null || $pageLimit >= 3;

        if ($published === null || $activePages->filter(fn (ContentPage $page): bool => $page->is_published && $page->published_at !== null)->count() < 2
            || $activePages->count() < $expectedActive
            || ! $pages->contains(fn (ContentPage $page): bool => $page->trashed())
            || ($expectedDraft && ! $activePages->contains(fn (ContentPage $page): bool => ! $page->is_published))) {
            return false;
        }
        if ($pageLimit !== null && ContentPage::where('page_kind', ContentPageKindEnum::SALES->value)->count() > $pageLimit) {
            return false;
        }
        if ($expectedUrls && ! $published->additionalUrls()->exists()) {
            return false;
        }
        if ($urlLimit !== null && $pages->contains(fn (ContentPage $page): bool => 1 + $page->additionalUrls()->count() > $urlLimit)) {
            return false;
        }

        return true;
    }

    private function assertReady(User $owner): void
    {
        $this->assertSubscription($owner);
        foreach (self::SHOPS as $spec) {
            $tenant = Tenant::where('user_id', $owner->id)->where('creation_key', $spec['key'])->where('slug', $spec['slug'])->first();
            if ($tenant === null || $tenant->status !== TenantStatus::ACTIVE || $tenant->provisioned_at === null
                || blank($tenant->schema_version) || ! $tenant->database()->manager()->databaseExists($tenant->database()->getName())) {
                throw new LogicException('Boutique de démonstration indisponible. Aucune donnée restaurée : '.$spec['slug']);
            }
            $domain = $tenant->domains()->where('is_primary', true)->first();
            if ($domain === null || $domain->domain !== $spec['slug'].'.'.config('tenancy.saas_base_domain') || ! $domain->isReadyAsPrimary()) {
                throw new LogicException('Domaine de démonstration indisponible : '.$spec['slug']);
            }
            $tenant->run(function () use ($tenant, $spec): void {
                $shop = app(ShopProfileService::class)->shop();
                if ($shop->tenant_uuid !== $tenant->uuid || ! Activity::forSubject($shop)->where('event', self::DONE)->exists()) {
                    throw new LogicException('Profil de démonstration incomplet : '.$spec['slug']);
                }
                foreach ([$shop->logo_media_id, $shop->favicon_media_id] as $mediaId) {
                    $media = $mediaId === null ? null : Media::find($mediaId);
                    if ($media === null || $media->disk !== 'local' || ! Storage::disk('local')->exists($media->storage_key)) {
                        throw new LogicException('Image de boutique indisponible : '.$spec['slug']);
                    }
                }
                foreach ($spec['categories'] as $name => $products) {
                    $category = Category::where('record_type', 1)->where('slug', 'demo-'.Str::slug($name))->where('is_active', true)->first();
                    if ($category === null) {
                        throw new LogicException('Catégorie de démonstration indisponible : '.$spec['slug']);
                    }
                    foreach ($products as $productName) {
                        $product = Product::where('category_id', $category->id)->where('slug', 'demo-'.Str::slug($productName))
                            ->where('status', PublicationStatusEnum::PUBLISHED->value)->whereNull('quota_disabled_at')->first();
                        if ($product === null) {
                            throw new LogicException('Produit de démonstration indisponible : '.$spec['slug']);
                        }
                        $image = Media::where('model_type', $product->getMorphClass())->where('model_id', $product->id)
                            ->where('collection_name', 'gallery')->where('is_primary', true)->first();
                        if ($image === null || $image->disk !== 'local' || ! Storage::disk('local')->exists($image->storage_key)) {
                            throw new LogicException('Image de produit indisponible : '.$spec['slug']);
                        }
                    }
                }
                if (! Appearance::where('state', AppearanceState::PUBLISHED->value)->exists()) {
                    throw new LogicException('Vitrine de démonstration indisponible : '.$spec['slug']);
                }
            });
        }
        if (! $this->atlasCatalogEnriched($owner)) {
            throw new LogicException('Stock ou personnalisation de démonstration non initialisé.');
        }
        if (! $this->landingPagesCompleted($owner)) {
            throw new LogicException('Landing Page demo content or granted quotas are incomplete.');
        }
    }

    private function needsDefault(User $owner): bool
    {
        return Subscription::where('user_id', $owner->id)->whereIn('status', [SubscriptionStatus::ACTIVE, SubscriptionStatus::TRIAL])
            ->where('agreed_amount', '0.00')->whereNull('period_ends_at')
            ->where('plan_id', '!=', app(FreePlanCatalog::class)->current()->id)
            ->whereHas('plan', fn ($query) => $query->where('code', '!=', LocalDemoLandingPlan::CODE))
            ->currentlyEffective()->exists();
    }

    private function eligibleOwner(User $owner): bool
    {
        return ! $owner->trashed() && $owner->status === UserStatus::ACTIVE && $owner->hasVerifiedEmail()
            && $owner->legal_verification_status === VerificationStatusEnum::VERIFIED
            && $owner->legal_verified_at !== null && $owner->legal_profile_version !== null
            && ! app(CentralUserAccess::class)->isStaff($owner);
    }

    private function restorableOwner(User $owner): bool
    {
        return hash_equals(self::RESTORABLE_EMAIL_HASH, hash('sha256', Str::lower(trim($owner->email))))
            && $owner->trashed() && $owner->status === UserStatus::DELETED
            && $owner->hasVerifiedEmail() && $owner->legal_verification_status === VerificationStatusEnum::VERIFIED
            && $owner->legal_verified_at !== null && $owner->legal_profile_version !== null
            && ! app(CentralUserAccess::class)->isStaff($owner) && ! $owner->permissions()->exists()
            && ! \App\Models\Central\Audit\Activity::forSubject($owner)->where('event', self::OWNER_RESTORED)->exists();
    }

    private function restoreDemoOwner(User $owner): User
    {
        return DB::transaction(function () use ($owner): User {
            $owner = User::withTrashed()->whereKey($owner->id)->lockForUpdate()->firstOrFail();
            if (! $this->restorableOwner($owner)) {
                throw new LogicException('Restauration de démonstration refusée.');
            }
            $root = User::where('status', UserStatus::ACTIVE)->whereHas('roles', fn ($query) => $query->where('name', 'root')->where('guard_name', 'central')->where('is_super_admin', true))->get()
                ->first(fn (User $user): bool => app(CentralUserAccess::class)->isSuperAdmin($user));
            if (! $root instanceof User || ! app(CentralUserAccess::class)->allows($root, 'saas.users.activate')) {
                throw new LogicException('Administrateur autorisé indisponible.');
            }
            $owner->restore();
            $owner->forceFill(['status' => UserStatus::ACTIVE])->save();
            activity('central')->causedBy($root)->performedOn($owner)->event(self::OWNER_RESTORED)
                ->log('Compte de démonstration DEV restauré sur autorisation explicite.');

            return $owner;
        }, 3);
    }

    private function assertSubscription(User $owner): void
    {
        $subscription = Subscription::where('user_id', $owner->id)
            ->whereIn('status', [SubscriptionStatus::ACTIVE, SubscriptionStatus::TRIAL])->currentlyEffective()->sole();
        if ($subscription->plan === null || $subscription->plan->trashed()) {
            throw new LogicException('L’abonnement actuel est indisponible. Aucune offre modifiée.');
        }
        if ($subscription->plan_id !== app(FreePlanCatalog::class)->current()->id
            && ! LocalDemoLandingPlan::isDedicatedSubscription($owner, $subscription)) {
            throw new LogicException('Le compte utilise une autre offre. Aucun abonnement existant n’a été remplacé.');
        }
        foreach (self::QUOTAS as $code => $limit) {
            $grant = $subscription->plan->features()->whereHas('feature', fn ($query) => $query->where('code', $code)->where('is_active', true))->first();
            if ($grant === null || ! $grant->is_active || ($grant->limit !== null && $grant->limit < $limit)) {
                throw new LogicException('Quota de démonstration insuffisant : '.$code);
            }
        }
    }

    private function assertShopReservations(?User $owner): void
    {
        foreach (self::SHOPS as $spec) {
            $matches = [];
            foreach (Tenant::query()->withTrashed()->where(fn ($query) => $query->where('slug', $spec['slug'])->orWhere('creation_key', $spec['key']))->cursor() as $existing) {
                $matches[] = $existing;
                if ($owner === null || $existing->trashed() || $existing->user_id !== $owner->id
                    || $existing->slug !== $spec['slug'] || $existing->creation_key !== $spec['key']) {
                    throw new LogicException('Collision avec une boutique existante : '.$spec['slug']);
                }
            }
            $domain = Domain::where('domain', $spec['slug'].'.'.config('tenancy.saas_base_domain'))->first();
            if ($domain !== null && (count($matches) !== 1 || $domain->tenant_id != $matches[0]->id)) {
                throw new LogicException('Domaine déjà occupé : '.$spec['slug']);
            }
            if ($matches === []) {
                $candidate = new Tenant(['slug' => $spec['slug']]);
                if ($candidate->database()->manager()->databaseExists($candidate->database()->getName())) {
                    throw new LogicException('Base orpheline existante. Aucune récupération implicite : '.$spec['slug']);
                }
            }
        }
    }

    /** @param DemoShop $spec */
    private function waitForShop(Tenant $tenant, User $owner, array $spec): Tenant
    {
        for ($attempt = 0; $attempt < 180; $attempt++) {
            $tenant->refresh();
            if ($tenant->user_id !== $owner->id || $tenant->creation_key !== $spec['key'] || $tenant->trashed()) {
                throw new LogicException('Identité de boutique incohérente.');
            }
            if ($tenant->status === TenantStatus::ACTIVE && $tenant->provisioned_at !== null && filled($tenant->schema_version)) {
                $domain = $tenant->domains()->where('is_primary', true)->first();
                if ($domain === null || $domain->domain !== $spec['slug'].'.'.config('tenancy.saas_base_domain')
                    || ! $domain->isReadyAsPrimary()
                    || ! $tenant->database()->manager()->databaseExists($tenant->database()->getName())) {
                    throw new LogicException('Boutique de démonstration non prête : '.$spec['slug']);
                }

                return $tenant;
            }
            if ($tenant->status !== TenantStatus::PROVISIONING) {
                throw new LogicException('Provisionnement non actif pour '.$spec['slug'].' : vérifier Déploiements. Aucun contournement.');
            }
            sleep(2);
        }
        throw new LogicException('Provisionnement non terminé : relancer le même seeder après le succès dans Déploiements.');
    }

    /**
     * @param  DemoShop  $spec
     * @return DemoGeography
     */
    private function geography(int $countryId, array $spec): array
    {
        $province = GeographicArea::selectable()->where('country_id', $countryId)->where('type', GeoZoneTypeEnum::PROVINCE)->where('code', $spec['province'])->sole();
        $municipality = GeographicArea::selectable()->where('country_id', $countryId)->where('type', GeoZoneTypeEnum::MUNICIPALITY)
            ->where('parent_id', $province->id)->get()->filter(fn ($row): bool => Str::slug($row->name_fr) === $spec['commune'])->sole();

        return ['province_uuid' => $province->uuid, 'municipality_uuid' => $municipality->uuid,
            'postal_code' => $spec['postal_code']];
    }

    /**
     * @param  DemoShop  $spec
     * @param  DemoGeography  $geo
     * @param  array<string, string>  $files
     */
    private function populate(User $owner, Tenant $tenant, array $spec, array $geo, array $files, int $index): void
    {
        $service = app(ShopProfileService::class);
        $shop = $service->shop();
        if ($shop->tenant_uuid !== $tenant->uuid || $tenant->owner?->uuid !== $owner->uuid) {
            throw new LogicException('Mauvais contexte tenant.');
        }
        $demoCompleted = Activity::forSubject($shop)->where('event', self::DONE)->exists();
        $catalogCompleted = $this->catalogCompleted($spec);
        if ($demoCompleted) {
            $actor = app(OwnerLoginService::class)->accept($owner->uuid, $tenant->uuid, hash('sha256', $owner->email));
            if (! $catalogCompleted) {
                $this->catalog($actor, $spec, $files['product']);
                activity()->causedBy($actor)->performedOn($shop)->event(self::CATALOG_DONE)->log('Catalogue de démonstration complété.');
                $this->command->info('Catalogue de démonstration complété : '.$spec['slug']);
            } else {
                $this->command->info('Déjà initialisée, données conservées : '.$spec['slug']);
            }
            $this->completeAtlasCatalog($actor, $spec);
            $this->landingPages($actor, $spec);

            return;
        }
        $actor = app(OwnerLoginService::class)->accept($owner->uuid, $tenant->uuid, hash('sha256', $owner->email));
        $limit = app(TenantQuotaService::class)->limit(Feature::PRODUCTS_CODE);
        $existingCount = Product::quotaCounted()->count();
        $needed = 0;
        foreach ($spec['categories'] as $names) {
            foreach ($names as $name) {
                if (! Product::withTrashed()->where('slug', 'demo-'.Str::slug($name))->exists()) {
                    $needed++;
                }
            }
        }
        if ($limit !== null && $existingCount + $needed > $limit) {
            throw new LogicException('Quota produits insuffisant. Aucun contournement.');
        }
        $this->profile($service, $actor, $spec, $files, $index);
        $this->addressAndSocial($actor, $spec, $geo);
        $categories = $this->catalog($actor, $spec, $files['product']);
        $this->appearance($actor, $spec, $categories, $files['banner']);
        $this->completeAtlasCatalog($actor, $spec);
        $this->landingPages($actor, $spec);
        if (! Activity::forSubject($shop)->where('event', self::CATALOG_DONE)->exists()) {
            activity()->causedBy($actor)->performedOn($shop)->event(self::CATALOG_DONE)
                ->log('Catalogue de démonstration complété.');
        }
        activity()->causedBy($actor)->performedOn($service->shop())->event(self::DONE)
            ->withProperties(['slug' => $spec['slug']])->log('Données de démonstration initialisées.');
        $this->command->info('Boutique initialisée : '.$spec['slug']);
    }

    /**
     * @param  DemoShop  $spec
     * @param  array<string, string>  $files
     */
    private function profile(ShopProfileService $service, TenantUser $actor, array $spec, array $files, int $index): void
    {
        $shop = $service->shop();
        $data = $shop->only(['business_type', 'theme_code', 'colors', 'cart_lifetime_days', 'locale', 'timezone']);
        $data['expected_state'] = $service->token($shop);
        $changed = false;
        foreach (['description' => $spec['description'], 'about' => $spec['about'], 'contact_email' => $spec['email'],
            'contact_phone' => $spec['phone'], 'contact_whatsapp' => $spec['whatsapp']] as $field => $value) {
            if (blank($shop->{$field})) {
                $data[$field] = $value;
                $changed = true;
            }
        }
        if (blank($shop->business_type) || $shop->business_type === 'OTHER') {
            $data['business_type'] = $index === 0 ? 'Mode et maison' : 'Électronique et informatique';
            $changed = true;
        }
        $logo = $shop->logo_media_id === null ? $this->upload($files['logo'.$index], 'logo-demo.png') : null;
        $favicon = $shop->favicon_media_id === null ? $this->upload($files['favicon'.$index], 'favicon-demo.png') : null;
        if ($changed || $logo !== null || $favicon !== null) {
            $service->update($actor, $data, $logo, $favicon);
        }
    }

    /**
     * @param  DemoShop  $spec
     * @param  DemoGeography  $geo
     */
    private function addressAndSocial(TenantUser $actor, array $spec, array $geo): void
    {
        $label = 'Point de vente démo — '.$spec['city'];
        if (! ShopAddress::withTrashed()->where('label', $label)->exists()) {
            $hours = [];
            foreach (['mon', 'tue', 'wed', 'thu', 'sat', 'sun'] as $day) {
                $hours[$day] = [['opens_at' => '09:00', 'closes_at' => '12:00', 'closes_next_day' => false], ['opens_at' => '14:00', 'closes_at' => '18:00', 'closes_next_day' => false]];
            }
            $hours['fri'] = [];
            app(ShopAddressService::class)->save($actor, [
                ...$geo, 'label' => $label, 'address' => 'Centre-ville de '.$spec['city'].', Algérie (emplacement indicatif de démonstration)',
                'phone' => $spec['phone'], 'latitude' => $spec['lat'], 'longitude' => $spec['lon'],
                'map_url' => 'https://www.openstreetmap.org/?mlat='.$spec['lat'].'&mlon='.$spec['lon'].'#map=16/'.$spec['lat'].'/'.$spec['lon'],
                'opening_hours' => $hours, 'position' => 0, 'visible' => true, 'is_primary' => ! ShopAddress::where('is_primary', true)->exists(),
            ]);
        }
        $position = 0;
        foreach ($spec['networks'] as $network => $url) {
            $title = $network.' — lien de démonstration';
            if (! ShopSocialLink::withTrashed()->where('label', $title)->exists()) {
                app(ShopSocialLinkService::class)->save($actor, ['network' => $network, 'url' => $url,
                    'label' => $title, 'address_uuid' => null, 'position' => $position, 'visible' => true]);
            }
            $position++;
        }
    }

    /**
     * @param  DemoShop  $spec
     * @return list<Category>
     */
    private function catalog(TenantUser $actor, array $spec, string $image): array
    {
        $categories = [];
        $i = 0;
        foreach ($spec['categories'] as $categoryName => $names) {
            $slug = 'demo-'.Str::slug($categoryName);
            $category = Category::withTrashed()->where('record_type', 1)->where('slug', $slug)->first();
            if ($category === null) {
                app(CategoryCreator::class)->create($actor, ['name' => $categoryName, 'slug' => $slug, 'parent_uuid' => null,
                    'description' => 'Découvrez notre sélection '.$categoryName.' (catalogue de démonstration).']);
                $category = Category::where('record_type', 1)->where('slug', $slug)->sole();
            }
            if ($category->trashed() || ! $category->is_active) {
                throw new LogicException('Catégorie de démonstration indisponible ; aucune modification automatique : '.$slug);
            }
            $categories[] = $category;
            foreach ($names as $name) {
                $i++;
                $productSlug = 'demo-'.Str::slug($name);
                $existing = Product::withTrashed()->where('slug', $productSlug)->first();
                if ($existing !== null) {
                    if ($existing->category_id != $category->id) {
                        throw new LogicException('Produit de démonstration déplacé : '.$productSlug);
                    }
                    if ($existing->trashed() || $existing->status === PublicationStatusEnum::ARCHIVED || $existing->quota_disabled_at !== null) {
                        throw new LogicException('Produit de démonstration indisponible ; aucune modification automatique : '.$productSlug);
                    }
                    $this->completeDemoProduct($actor, $existing, $i, $image, $spec['slug']);
                    $existing->refresh();
                    if ($existing->status === PublicationStatusEnum::DRAFT) {
                        $editor = app(ProductEditor::class);
                        app(ProductPublication::class)->change($actor, $existing->uuid, [
                            'action' => 'publish', 'expected_state' => $editor->state($existing),
                        ]);
                    }

                    continue;
                }
                $customizable = $spec['slug'] === 'demo-atlas' && $name === 'Pochette textile';
                $product = app(ProductCreator::class)->create($actor, [
                    'name' => $name, 'slug' => $productSlug, 'category_uuid' => $category->uuid,
                    'brand' => $spec['name'], 'short_description' => 'Produit de démonstration — '.$name,
                    'description' => 'Fiche fictive destinée aux essais de catalogue, de présentation et de publication.',
                    'sale_unit' => 'pièce', 'sku' => strtoupper($spec['slug']).'-'.str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                    'sale_price' => (string) (1200 + 350 * $i), 'unit_cost' => (string) (600 + 200 * $i),
                    'images' => $i === 1 ? [$this->upload($image, 'produit-demo.png'), $this->upload($image, 'produit-demo-secondaire.png')] : [$this->upload($image, 'produit-demo.png')],
                    'image_alt' => $i === 1 ? ['Visuel principal de démonstration', 'Autre vue du produit'] : ['Visuel de démonstration'], 'primary_image' => 0,
                    'publish' => true, 'allows_customization' => $customizable,
                    'customization_instructions' => $customizable ? 'Indiquez le texte ou le détail à personnaliser.' : null,
                ]);
                $this->completeDemoProduct($actor, $product, $i, $image, $spec['slug']);
            }
        }

        return $categories;
    }

    /** @param DemoShop $spec */
    private function completeAtlasCatalog(TenantUser $actor, array $spec): void
    {
        if ($spec['slug'] !== 'demo-atlas') {
            return;
        }

        $shop = app(ShopProfileService::class)->shop();
        if (Activity::forSubject($shop)->where('event', self::CATALOG_ENRICHED)->exists()) {
            return;
        }

        $products = Product::whereIn('slug', array_keys(self::ATLAS_INITIAL_STOCK))->get()->keyBy('slug');
        if ($products->count() !== count(self::ATLAS_INITIAL_STOCK)) {
            throw new LogicException('Catalogue Atelier Atlas incomplet ; stock non initialisé.');
        }

        $pochette = $products->get('demo-pochette-textile');
        if (! $pochette instanceof Product) {
            throw new LogicException('Pochette textile de démonstration introuvable.');
        }
        if (! $pochette->allows_customization || blank($pochette->customization_instructions)) {
            $editor = app(ProductEditor::class);
            $categoryUuid = Category::whereKey($pochette->category_id)->value('uuid');
            if (! is_string($categoryUuid)) {
                throw new LogicException('Catégorie de la Pochette textile indisponible.');
            }
            $editor->update($actor, $pochette->uuid, [
                'expected_state' => $editor->state($pochette),
                'category_uuid' => $categoryUuid,
                'name' => $pochette->name,
                'slug' => $pochette->slug,
                'description' => $pochette->description,
                'sale_unit' => $pochette->sale_unit,
                'allows_customization' => true,
                'customization_instructions' => filled($pochette->customization_instructions)
                    ? $pochette->customization_instructions : 'Indiquez le texte ou le détail à personnaliser.',
            ]);
        }

        $stock = app(StockManager::class);
        $db = DB::connection('tenant');
        foreach (self::ATLAS_INITIAL_STOCK as $slug => $quantities) {
            /** @var Product $product */
            $product = $products->get($slug);
            $variants = $product->variants()->where('is_active', true)->whereNull('deleted_at')->get()->keyBy('label');
            if ($variants->count() !== count($quantities) || array_diff(array_keys($quantities), $variants->keys()->all()) !== []) {
                throw new LogicException('Variantes publiques inattendues pour '.$slug.' ; stock non modifié.');
            }

            foreach ($quantities as $label => $quantity) {
                $variant = $variants->get($label);
                $hasHistory = $db->table('stock_movements')->where('variant_id', $variant->id)->exists();
                if ($hasHistory) {
                    if (! $stock->consistent($variant)) {
                        throw new LogicException('Journal de stock incohérent pour '.$slug.' / '.$label.' ; stock conservé.');
                    }

                    continue;
                }
                if ($variant->used_at !== null || ! $stock->consistent($variant)) {
                    throw new LogicException('Stock préexistant sans journal pour '.$slug.' / '.$label.' ; stock conservé.');
                }

                $stock->record($actor, $variant->uuid, [
                    'type' => 1,
                    'quantity' => $quantity,
                    'note' => 'Stock initial de démonstration Atelier Atlas.',
                    'operation_uuid' => (string) Str::uuid(),
                    'expected_state' => $stock->state($variant),
                ]);
                $variant->refresh();
                if (! $stock->consistent($variant)) {
                    throw new LogicException('Stock initial incohérent après enregistrement pour '.$slug.' / '.$label.'.');
                }
            }
        }

        activity()->causedBy($actor)->performedOn($shop)->event(self::CATALOG_ENRICHED)
            ->log('Stocks et personnalisation du catalogue de démonstration initialisés.');
    }

    private function completeDemoProduct(TenantUser $actor, Product $product, int $position, string $image, string $shopSlug): void
    {
        $gallery = Media::where('model_type', $product->getMorphClass())->where('model_id', $product->id)
            ->where('collection_name', 'gallery')->count();
        if ($position === 1 && $gallery < 2) {
            app(ProductImageService::class)->add($actor, $product->uuid,
                ['alt_text' => 'Autre vue du produit de démonstration', 'is_primary' => false], $this->upload($image, 'produit-demo-secondaire.png'));
        }

        $axes = match ($position) {
            2 => [['name' => 'Couleur', 'display_type' => 1, 'values' => [['name' => 'Bleu', 'code' => 'bleu', 'color' => '#2563EB'], ['name' => 'Rouge', 'code' => 'rouge', 'color' => '#DC2626']]]],
            3 => [['name' => 'Taille', 'display_type' => 3, 'values' => [['name' => 'S', 'code' => 's'], ['name' => 'M', 'code' => 'm'], ['name' => 'L', 'code' => 'l'], ['name' => 'XL', 'code' => 'xl']]]],
            4 => [['name' => 'Couleur', 'display_type' => 1, 'values' => [['name' => 'Noir', 'code' => 'noir', 'color' => '#111827'], ['name' => 'Beige', 'code' => 'beige', 'color' => '#D6C3A5']]],
                ['name' => 'Taille', 'display_type' => 2, 'values' => [['name' => 'S', 'code' => 's'], ['name' => 'M', 'code' => 'm']]]],
            7 => $shopSlug === 'demo-nova' ? [['name' => 'Puissance', 'display_type' => 3,
                'values' => [['name' => '45 W', 'code' => '45w'], ['name' => '65 W', 'code' => '65w'], ['name' => '120 W', 'code' => '120w']]]] : [],
            default => [],
        };
        $options = app(ProductOptions::class);
        foreach ($axes as $axis) {
            $db = DB::connection('tenant');
            $existingAxis = $db->table('product_options')->where('product_id', $product->id)->where('record_type', 1)
                ->where('name', $axis['name'])->whereNull('deleted_at')->first();
            if ($existingAxis !== null) {
                $existingValues = $db->table('product_options')->where('parent_id', $existingAxis->id)->where('record_type', 2)
                    ->whereNull('deleted_at')->orderBy('position')->get();
                $missing = array_values(array_filter($axis['values'], fn (array $value): bool => ! $existingValues->contains(
                    fn (object $row): bool => $row->identity_code === $value['code']
                )));
                if ($missing !== []) {
                    $bases = $options->extensionBases($product, (string) $existingAxis->uuid);
                    $newValues = [];
                    foreach ($missing as $index => $value) {
                        $rows = [];
                        foreach ($bases as $base) {
                            $source = ProductVariant::where('uuid', $base['uuid'])->firstOrFail();
                            $rows[$base['uuid']] = [
                                'sku' => Str::limit($source->sku.'-'.Str::slug($value['code']), 255, ''),
                                'price' => number_format((float) $source->sale_price + (($index + 1) * 100), 2, '.', ''),
                                'cost' => number_format((float) $source->unit_cost + (($index + 1) * 50), 2, '.', ''),
                            ];
                        }
                        $newValues[] = [...$value, 'variants' => $rows];
                    }
                    $options->update($actor, $product->uuid, [
                        'expected_state' => $options->state($product), 'axis_uuid' => $existingAxis->uuid,
                        'name' => $existingAxis->name, 'display_type' => (int) $existingAxis->display_type,
                        'position' => (int) $existingAxis->position,
                        'values' => $existingValues->map(fn (object $value): array => [
                            'uuid' => $value->uuid, 'name' => $value->name, 'code' => $value->identity_code,
                            'color' => $value->color_hex,
                        ])->all(),
                        'new_values' => $newValues,
                    ]);
                    $product->refresh();
                }

                continue;
            }
            $variants = $product->variants()->where('is_active', true)->orderBy('uuid')->get();
            $values = $axis['values'];
            $rows = [];
            foreach ($variants as $variant) {
                foreach ($values as $index => $_value) {
                    $rows[$variant->uuid][$index] = ['sku' => $variant->sku.'-'.strtolower($axis['name']).'-'.$index,
                        'price' => number_format((float) $variant->sale_price + ($index * 100), 2, '.', ''),
                        'cost' => number_format((float) $variant->unit_cost + ($index * 50), 2, '.', '')];
                }
            }
            $options->add($actor, $product->uuid, ['expected_state' => $options->state($product), 'name' => $axis['name'],
                'display_type' => $axis['display_type'], 'values' => $values, 'variants' => $rows]);
            $product->refresh();
        }

        if (in_array($position, [6, 7], true) && ! ProductPromotion::where('product_id', $product->id)->exists()) {
            app(ProductPromotionManager::class)->create($actor, $product->uuid, ['name' => $position === 6 ? 'Démo — 50 %' : 'Démo — dès 3 unités',
                'discount_type' => 1, 'value' => '50.00', 'minimum_quantity' => $position === 6 ? 1 : 3, 'priority' => 0,
                'started_at' => null, 'ended_at' => null]);
        }
    }

    /** @return array{Appearance, Appearance} */
    private function versions(): array
    {
        return [Appearance::where('state', AppearanceState::DRAFT->value)->sole(), Appearance::where('state', AppearanceState::PUBLISHED->value)->sole()];
    }

    /**
     * @param  DemoShop  $spec
     * @param  list<Category>  $categories
     */
    private function appearance(TenantUser $actor, array $spec, array $categories, string $banner): void
    {
        app(AppearanceService::class)->initialize();
        $publication = app(AppearancePublicationService::class);
        foreach (['header_template' => 'header', 'footer_template' => 'footer', 'home_template' => 'home', 'category_template' => 'category'] as $field => $key) {
            [$draft, $published] = $this->versions();
            // Do not replace a non-default selection on a partially initialized shop.
            if ($published->{$field} === 'classic' && $draft->{$field} === 'classic' && $spec[$key] !== 'classic') {
                $publication->applyTemplate($actor, $draft->version, $published->version, $field, $spec[$key]);
            }
        }
        [$draft, $published] = $this->versions();
        if (! $draft->pages()->whereNull('category_id')->exists() && ! $published->pages()->whereNull('category_id')->exists()) {
            $publication->publishPage($actor, $draft->version, $published->version, null, 'Bienvenue chez '.$spec['name'],
                $spec['description'], [], [$this->upload($banner, 'banniere-demo.png')], true);
        }
        foreach ($categories as $category) {
            [$draft, $published] = $this->versions();
            if (! $draft->pages()->where('category_id', $category->id)->exists() && ! $published->pages()->where('category_id', $category->id)->exists()) {
                $publication->publishPage($actor, $draft->version, $published->version, $category->uuid, null, null,
                    [], [$this->upload($banner, 'categorie-demo.png')], false);
            }
        }
    }

    private function upload(string $path, string $name): UploadedFile
    {
        // Synthetic local file, not an HTTP upload. The real media services still validate and store it.
        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    /** @return array<string, string> */
    private function images(): array
    {
        $encoded = [
            'product' => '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',
            'banner' => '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',
            'logo0' => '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',
            'favicon0' => 'iVBORw0KGgoAAAANSUhEUgAAAEAAAABACAIAAAAlC+aJAAAC9UlEQVR42mM0DPNjGMqAiWGIg1EPjHpg1AOjHhj1wKgHRj0w6oFRDwxhwEJd40QFhbZPn8fEyIhLgX9+xuMXzwdvDHjbOeJxPQMDg4+d46BOQgTd52PnyIjXhwPpAW1lVSUZWfxqJEXFjDW1B6kHfO2diIol4pTR2wOsLCzuVrbEqHSxsOZk5xh0HrA1MuXn5SVGJRcHh5O55aDzANb08+Pnz4+fP2NT7Di4PCDIx29taIwpfvDsqT0nj2GKm2jrSYiIDiIPeNrYsTAzY4pvP3Jw+5GDWGxlZPS2cxhEHsBasHz6+uX4xfPnb1x7+fYttgrBabB4QEVWXkNBCVN878njv//8+f///67jhzFl5SWl9NQ0BoUHfB2wh+UOWOLZfuQQJfUGbT3AxMTkZWOPKf7m/fuz165A2Dfu3334/BmmGjdLGzZWtgH2gJW+obCAIKb4ruOH//3/j4iNo1gigZeb297EbIA9gCsZoCWbHdjKIqqkIoo8gCsIn7x8cfXubWSRh8+f3bh/F2sEiggKDpgHcCVirAlmx9HDOLKQw4B5AHf6wZJgdh479B8pVyDVIY4D4wE5HAX5rYf37z99gin+8u3b8zeuYa9GFJUHoE/si6MqVZNXPLdyI6kxiTWH0DAGGKnXmMHTlKKhB0y0danVnGRgYBDg5bMxNKGrB3yp2i2kxEByPMDJzuFMvS4VtENnbCrAy0cnD7hYWFGxUwstTJiZPazt6FQK4RpWaJ09be2enQS1u1pYdxaWYU1FK3ZsoXkMSIiImmjpYIr//ft378njxJhw+PyZ7z9/YIprKikry8jR3AO4htZOXb304fMnYkz48fPn4bNnqDVkRI4HsIrvxNbUwQV2Hseu2NvWgYmJiYYe0FfTkJOUwhT//efP/tMniDfn6PlzX79/xxQXERS00DOgoQdwldYnLp3//PUr8eb8+v3r4JmTWKX87J1JaxOMLrcZ9cCoB0Y9MOqBUQ+MemDUA6MeGPXAqAdGPTBUAQBMDtWNMhEHBQAAAABJRU5ErkJggg==',
            'logo1' => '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',
            'favicon1' => 'iVBORw0KGgoAAAANSUhEUgAAAEAAAABACAIAAAAlC+aJAAACCklEQVR42mPUc8tlGMqAiWGIg1EPjHpg1AOjHhj1wKgHRj0w6oFRDwxhwEKethMbezg52LBKLVyzr2/2Bjx6eXk4j6ztxBS/fONhTH7vwMdAhJ+tuIjAEE5C7GysGTGeQzsPBLibK8iIDWEPMDEx5ST4DO1SyMVGX1tNbgh7gJGRMS/Jd2jXAxaG6uaGakO7IstP8hvaHtBWk3OxMRgyHnj99uOT52/RBHMSvJmYmIaGB/78/Ttt0VY0QUVZcX838yGThLbtP3vz3lM0wYwYD3Y21qHhgf///0+evxlNUEJUMMzXZshk4sOnrp27chdNMCXCjZuLY8iUQhPnbkITEeDjTghxGjIeuHDt/sETV9AEY4IchQR4h0w9MGn+5n///yOLcHGyp0W5DxkP3HnwfNu+M2iCId7WUuJCQ6Ymnrpw6+8/f5FFWFmYs+O9h4wHnr18t2brUTRBLycTFQXJIdMWmrVs57fvP1HsY2TMS/QdMh549+Hz4nX70QSNdJSHjAcYGBgWrt774ePXodqcZmBg+Pr955wVu4awBxgYGFZuPvz81fsh7IFfv//MWLx9CHuAgYFh055T9x69GMIe+Pfv3+QFW4awBxgYGPYdvXT5xsMh7AEGBoYJGM3sIeaBM5duHztznbpmMo4utxn1wKgHRj0w6oFRD4x6YNQDox4Y9cCoB0Y9MFQBAB0gjD6PvvvQAAAAAElFTkSuQmCC',
        ];
        $files = [];
        try {
            foreach ($encoded as $key => $base64) {
                $path = tempnam(sys_get_temp_dir(), 'aydra-demo-');
                if ($path === false) {
                    throw new LogicException('Fichier temporaire indisponible.');
                }
                $files[$key] = $path;
                $data = base64_decode($base64, true);
                if ($data === false || file_put_contents($path, $data) !== strlen($data) || getimagesize($path) === false) {
                    throw new LogicException('Visuel local invalide.');
                }
            }

            return $files;
        } catch (\Throwable $exception) {
            foreach ($files as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            throw $exception;
        }
    }
}

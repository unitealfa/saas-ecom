<?php

require_once dirname(__DIR__, 2).'/Support/QuotaChoiceFixtures.php';

use App\Enums\Central\Tenants\StatusEnum as TenantStatus;
use App\Enums\MediaVisibilityEnum;
use App\Enums\Tenant\Storefront\ContentPageKindEnum;
use App\Enums\Tenant\Users\MembershipStatusEnum;
use App\Enums\VerificationStatusEnum;
use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Catalog\Tag;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Products\ProductVariant;
use App\Models\Tenant\Storefront\Appearance;
use App\Models\Tenant\Storefront\ContentPage;
use App\Models\Tenant\Users\User as LocalUser;
use App\Models\User;
use App\Services\Central\Plans\FreePlanCatalog;
use App\Services\Central\Subscriptions\DefaultSubscription;
use App\Services\Tenant\Auth\OwnerLoginService;
use App\Services\Tenant\Authorization\AuthorizationUpgradeService;
use App\Services\Tenant\Authorization\TenantAuthorizationMode;
use App\Services\Tenant\Authorization\TenantPermissionCatalog;
use App\Services\Tenant\Products\ProductEditor;
use App\Services\Tenant\Products\ProductOptions;
use App\Services\Tenant\Products\ProductPublication;
use App\Services\Tenant\Products\ProductVariantEditor;
use App\Services\Tenant\Storefront\LandingPageManager;
use App\Services\Tenant\Storefront\LandingPageMarkup;
use App\Services\Tenant\Storefront\LandingPageTemplates;
use App\Services\Tenant\Storefront\PublicCatalog;
use Database\Factories\Central\DomainFactory;
use Database\Seeders\Central\FreePlanSeeder;
use Database\Seeders\Central\LandingPageQuotaFeatureSeeder;
use Database\Seeders\Central\ProductQuotaFeatureSeeder;
use Database\Seeders\Central\TenantTeamQuotaFeatureSeeder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

afterEach(function (): void {
    tenancy()->end();
    foreach (Tenant::withTrashed()->get() as $tenant) {
        TestCase::dropIsolatedMysqlDatabase($tenant->database()->getName());
    }
});

test('verified owners enter their shop once through a browser-bound signed grant', function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $this->seed(FreePlanSeeder::class);
    $this->seed(TenantTeamQuotaFeatureSeeder::class);
    $this->seed(ProductQuotaFeatureSeeder::class);
    $this->seed(LandingPageQuotaFeatureSeeder::class);
    $plan = Plan::factory()->create(['name' => 'roles Free', 'is_active' => true,
        'monthly_price' => '0.00', 'annual_price' => '0.00']);
    foreach ([Feature::SHOPS_CODE => 2, Feature::TEAM_CUSTOM_ROLES_CODE => 3, Feature::TEAM_MEMBERS_CODE => 2,
        Feature::LANDING_PAGES_CODE => 1, Feature::LANDING_PAGE_URLS_CODE => 2] as $code => $limit) {
        PlanFeature::factory()->create(['plan_id' => $plan->id,
            'feature_id' => Feature::where('code', $code)->sole()->id, 'limit' => $limit, 'is_active' => true]);
    }
    Plan::where('is_default', true)->update(['is_default' => null]);
    $plan->forceFill(['is_default' => true])->save();
    PlanFeature::factory()->create(['plan_id' => $plan->id, 'feature_id' => Feature::where('code', Feature::PRODUCTS_CODE)->sole()->id, 'limit' => 1, 'is_active' => true]);
    $admin = User::factory()->create();
    $owner = User::factory()->create(['legal_verified_by_id' => $admin->id, 'legal_verification_status' => VerificationStatusEnum::VERIFIED,
        'legal_verified_at' => now(), 'legal_profile_version' => 1]);
    expect(app(DefaultSubscription::class)->ensure($owner)->plan_id)->toBe($plan->id);
    $tenant = Tenant::factory()->create(['user_id' => $owner->id]);
    $tenant->forceFill(['status' => TenantStatus::ACTIVE])->save();
    $domain = DomainFactory::new()->create(['tenant_id' => $tenant->id,
        'domain' => $tenant->slug.'.aydra.localhost', 'is_primary' => true,
        'verification_status' => VerificationStatusEnum::VERIFIED, 'verified_at' => now()]);
    config(['session.driver' => 'database']);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    $base = rtrim($domain->publicUrl(), '/');
    $this->get($base)->assertOk()->assertSee($tenant->shop_name);
    $this->get($base.'/login')->assertOk()->assertSee('E-mail employé')
        ->assertSee('Propriétaire : se connecter avec mon compte Aydra')
        ->assertSee('href="'.route('owner.shops.access', $tenant).'"', false);
    $this->get($base.'/admin')->assertRedirect($base.'/login');
    $cookieName = 'aydra_tenant_'.$tenant->id;
    $this->get($base.'/auth/owner/start')
        ->assertRedirect($base.'/login')
        ->assertHeader('Cache-Control', 'no-store, private');
    $this->get($base.'/auth/owner')
        ->assertRedirect($base.'/login');
    $this->get($base.'/admin')->assertRedirect($base.'/login');
    $entry = route('owner.shops.access', $tenant);
    $start = $this->actingAs($owner, 'central')->get($entry)->assertRedirect()->headers->get('Location');
    expect($start)->toStartWith($base.'/auth/owner/start?');
    $handoff = $this->get($start)->assertRedirect();
    $access = $handoff->headers->get('Location');
    $cookie = $handoff->getCookie($cookieName, decrypt: false);
    expect($cookie)->not->toBeNull();
    $this->withUnencryptedCookie($cookieName, $cookie->getValue());
    $grant = $this->actingAs($owner, 'central')->get($access)->assertRedirect();
    $target = $grant->headers->get('Location');
    expect(str_starts_with($target, $base.'/auth/owner?'))->toBeTrue();
    expect(URL::hasValidSignature(Request::create($target), absolute: false))->toBeTrue();
    $this->withoutExceptionHandling();
    $accepted = $this->get($target)->assertRedirect($base.'/admin');
    $tenantSessionId = request()->session()->getId();
    expect(DB::connection('mysql')->table('sessions')->where('id', $tenantSessionId)->exists())->toBeFalse();
    expect($tenant->run(fn () => DB::connection('tenant')->table('sessions')->where('id', $tenantSessionId)->exists()))->toBeTrue();
    $this->withUnencryptedCookie($cookieName, $accepted->getCookie($cookieName, decrypt: false)->getValue());
    $this->withExceptionHandling();
    tenancy()->end();
    $collaboratorUuid = $tenant->run(function () use ($owner): string {
        $local = LocalUser::where('central_user_uuid', $owner->uuid)->sole();
        $collaborator = LocalUser::factory()->create();
        $local->revokePermissionTo(['shop.storefront.media.update', 'shop.storefront.header.update']);
        activity()->performedOn($local)->event('tenant_member_permission_revoke')
            ->withProperties(['permission' => 'shop.storefront.header.update'])->log('Révocation de test');
        DB::connection('tenant')->table('tenant_authorization_state')->where('id', 1)->update(['storefront_owner_upgraded' => false]);
        $migration = require database_path('migrations/tenant/2026_12_09_130000_grant_existing_owner_storefront_permissions.php');
        $migration->up();
        $local->unsetRelation('permissions');
        expect($local->hasDirectPermission('shop.storefront.media.update'))->toBeTrue()
            ->and($local->hasDirectPermission('shop.storefront.header.update'))->toBeFalse()
            ->and($collaborator->hasDirectPermission('shop.storefront.media.update'))->toBeFalse();
        $local->revokePermissionTo('shop.storefront.media.update');
        $migration->up();
        $local->unsetRelation('permissions');
        expect($local->hasDirectPermission('shop.storefront.media.update'))->toBeFalse();
        $local->givePermissionTo(['shop.storefront.media.update', 'shop.storefront.header.update']);

        return $collaborator->uuid;
    });
    $this->get($base.'/admin')->assertOk()->assertSee('Profil de la boutique')
        ->assertSee('Personnel')->assertSee('Profils et rôles')->assertSee('Permissions')->assertSee('Équipe');
    $this->get($base.'/admin/shop/profile')->assertOk();
    $this->get($base.'/admin/apparence')->assertOk()->assertSee('Vue de la boutique');
    $this->post($base.'/admin/apparence/initialiser')->assertRedirect();
    $this->get($base.'/admin/apparence')->assertOk()->assertSee('Contenu')
        ->assertSee('Aperçu privé du brouillon')->assertSee('Voir la version publiée')
        ->assertDontSee('Enregistrer le brouillon')->assertDontSee('Abandonner le brouillon')
        ->assertDontSee('Pages catégories');
    $this->get($base.'/admin/apparence/en-tete')->assertOk()->assertSee('Classique')
        ->assertSee('Template actif')->assertSee('Aperçu privé de l’en-tête')
        ->assertSee('Ordinateur')->assertSee('Mobile');
    $this->get($base.'/admin/apparence/en-tete?candidate=classic')->assertOk();
    $this->get($base.'/admin/apparence/en-tete?candidate=unknown')->assertRedirect();
    expect(request()->session()->get('errors.default.messages.template'))->not->toBeEmpty();
    $this->get($base.'/admin/apparence/apercu?preview_family=header&candidate=classic')
        ->assertOk()->assertSee('Accueil')->assertDontSee('Sous-catégories de');
    $this->get($base.'/admin/apparence/pied-de-page')->assertOk()->assertSee('Classique')
        ->assertSee('Template actif')->assertSee('Aperçu privé du pied de page')
        ->assertSee('Ordinateur')->assertSee('Mobile');
    $this->get($base.'/admin/apparence/pied-de-page?candidate=classic')->assertOk();
    $this->get($base.'/admin/apparence/pied-de-page?candidate=unknown')->assertRedirect();
    expect(request()->session()->get('errors.default.messages.template'))->not->toBeEmpty();
    $this->get($base.'/admin/apparence/apercu?preview_family=footer&candidate=classic')
        ->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    $this->get($base.'/admin/apparence/templates')->assertOk()->assertSee('Classique')->assertSee('Appliquer');
    $this->get($base.'/admin/apparence/apercu?preview_family=home&candidate=classic')->assertOk();
    $this->get($base.'/admin/apparence/apercu?preview_family=home&candidate=unknown')->assertRedirect();
    expect(request()->session()->get('errors.default.messages.template'))->not->toBeEmpty();
    tenancy()->end();
    $tenant->run(fn () => LocalUser::where('central_user_uuid', $owner->uuid)->sole()->revokePermissionTo('shop.storefront.preview'));
    $this->get($base.'/admin/apparence/apercu?preview_family=home&candidate=classic')->assertForbidden();
    $this->get($base.'/admin/apparence/apercu?preview_family=header&candidate=classic')->assertForbidden();
    $this->get($base.'/admin/apparence/apercu?preview_family=footer&candidate=classic')->assertForbidden();
    $this->get($base.'/admin/apparence/en-tete')->assertOk()->assertDontSee('Aperçu privé de l’en-tête');
    $this->get($base.'/admin/apparence/pied-de-page')->assertOk()->assertDontSee('Aperçu privé du pied de page');
    tenancy()->end();
    $tenant->run(fn () => LocalUser::where('central_user_uuid', $owner->uuid)->sole()->givePermissionTo('shop.storefront.preview'));
    $version = $tenant->run(fn () => Appearance::where('state', 1)->sole()->version);
    expect($version)->toBe(1);
    $this->put($base.'/admin/apparence/templates', ['version' => $version, 'published_version' => 1, 'page' => 'home', 'template' => 'classic'])->assertRedirect();
    $this->put($base.'/admin/apparence/templates', ['version' => $version, 'published_version' => 1, 'page' => 'home', 'template' => 'classic'])->assertRedirect();
    expect(request()->session()->get('errors.default.messages.version'))->not->toBeEmpty();
    $this->put($base.'/admin/apparence/contenu', ['version' => 2, 'title' => 'Titre brouillon', 'body' => 'Texte privé'])->assertRedirect();
    $this->get($base.'/admin/apparence/apercu')->assertOk()->assertSee('Titre brouillon')->assertSee('Texte privé');
    $this->get($base)->assertOk()->assertDontSee('Titre brouillon')->assertDontSee('Texte privé');
    $this->withCredentials()->postJson($base.'/admin/apparence/publier', ['version' => 3, 'published_version' => 2, 'content_present' => 1, 'images_present' => 1,
        'title' => 'Titre publié en un clic', 'body' => 'Texte publié', 'images' => []])
        ->assertOk()->assertJsonPath('message', 'Page publiée.');
    $this->get($base)->assertOk()->assertSee('Titre publié en un clic')->assertSee('Texte publié');
    $this->get($base.'/admin/apparence/apercu')->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('Cache-Control', 'no-store, private');
    $this->get($base.'/admin/permissions')->assertOk();
    $this->get($base.'/admin/categories')->assertOk()->assertSee('Catégories')->assertSee('Aucune catégorie trouvée.');
    $this->get($base.'/admin/products/create')->assertOk()->assertSee('Aucune catégorie n’est disponible dans cette boutique.')->assertSee('Créer une catégorie');
    $this->get($base.'/admin/categories/create')->assertOk()->assertSee('Catégorie parente');
    $this->get($base.'/admin/tags/create')->assertOk()->assertSee('Créer une étiquette');
    $this->post($base.'/admin/tags', ['name' => 'Été', 'slug' => 'ete'])->assertRedirect();
    $this->post($base.'/admin/tags', ['name' => 'Autre', 'slug' => 'ete'])->assertRedirect();
    tenancy()->end();
    [$tagUuid, $tagVersion] = $tenant->run(function () {
        $tag = Tag::where('slug', 'ete')->sole();

        return [$tag->uuid, hash('sha256', json_encode($tag->getRawOriginal(), JSON_THROW_ON_ERROR))];
    });
    $this->get($base.'/admin/tags')->assertOk()->assertSee('Été');
    $this->get($base.'/admin/tags/'.$tagUuid.'/edit')->assertOk()->assertSee('Modifier l’étiquette');
    $this->put($base.'/admin/tags/'.$tagUuid, ['name' => 'Été 2027', 'slug' => 'ete', 'is_active' => 0, 'expected_state' => $tagVersion])->assertRedirect();
    $this->put($base.'/admin/tags/'.$tagUuid, ['name' => 'Ancien formulaire', 'slug' => 'ete', 'is_active' => 1, 'expected_state' => $tagVersion])->assertRedirect();
    $this->post($base.'/admin/categories', ['name' => 'Vêtements', 'slug' => 'vetements', 'description' => 'Description de la catégorie'])
        ->assertRedirect();
    tenancy()->end();
    $parentUuid = $tenant->run(fn () => Category::where('slug', 'vetements')->sole()->uuid);
    $this->get($base.'/admin/apparence?category='.$parentUuid)->assertOk()
        ->assertSee('Vêtements')->assertSee('Aperçu privé du brouillon');
    $this->get($base.'/admin/apparence/categories?category='.$parentUuid)
        ->assertRedirect(route('tenant.admin.storefront.index', ['category' => $parentUuid]));
    $this->get($base.'/admin/apparence/apercu?preview_family=header&candidate=classic')
        ->assertOk()->assertSee('Vêtements')->assertSee('preview_family=header');
    $this->get($base.'/admin/apparence/apercu?preview_family=footer&candidate=classic')
        ->assertOk()->assertSee('Vêtements')->assertSee('preview_family=footer');
    $this->put($base.'/admin/apparence/contenu', ['version' => 4, 'category' => $parentUuid,
        'title' => 'Présentation catégorie', 'body' => 'Texte catégorie'])->assertRedirect();
    expect(request()->session()->get('errors.default.messages.category'))->not->toBeEmpty();
    $this->put($base.'/admin/apparence/contenu', ['version' => 4, 'category' => $parentUuid])->assertRedirect();
    $preview = $this->get($base.'/admin/apparence/apercu?category='.$parentUuid)->assertOk()
        ->assertSee('Vêtements')->assertSee('Description de la catégorie')->assertDontSee('Présentation catégorie');
    $public = $this->get($base.'/categories/vetements')->assertOk()->assertSee('Description de la catégorie')->assertDontSee('Présentation catégorie');
    expect(preg_match('~<h1 data-storefront-preview-title[^>]*>.*?</h1>~s', $preview->getContent(), $previewTitle))->toBe(1)
        ->and(preg_match('~<h1 data-storefront-preview-title[^>]*>.*?</h1>~s', $public->getContent(), $publicTitle))->toBe(1)
        ->and($previewTitle[0])->toBe($publicTitle[0]);
    $this->get($base.'/categories/vetements')->assertOk()
        ->assertSee('Vêtements')->assertSee("Aucun produit dans cette catégorie pour l'instant.", false);
    $this->get($base.'/categories/inconnue')->assertNotFound();
    $this->get($base.'/admin/products/create')->assertOk()->assertSee('Créer un produit physique');
    $this->post($base.'/admin/products', ['name' => 'Sac', 'slug' => 'sac', 'category_uuid' => $parentUuid,
        'sale_unit' => 'pièce', 'sku' => 'SAC-1', 'sale_price' => '100.00', 'unit_cost' => '50.00'])->assertRedirect();
    $this->post($base.'/admin/products', ['name' => 'Sac deux', 'slug' => 'sac-deux', 'category_uuid' => $parentUuid,
        'sale_unit' => 'pièce', 'sku' => 'SAC-2', 'sale_price' => '100.00', 'unit_cost' => '50.00'])->assertRedirect();
    $this->get($base.'/categories/vetements')->assertOk()->assertDontSee('Sac')
        ->assertSee("Aucun produit dans cette catégorie pour l'instant.", false);
    tenancy()->end();
    [$productUuid, $productState] = $tenant->run(function () {
        $product = Product::sole();

        return [$product->uuid, hash('sha256', json_encode($product->getRawOriginal(), JSON_THROW_ON_ERROR))];
    });
    $this->get($base.'/admin/products')->assertOk()->assertSee('Sac');
    $this->get($base.'/admin/products/'.$productUuid.'/edit')->assertOk()->assertSee('Informations du produit');
    $this->get($base.'/admin/products/'.$productUuid.'/options')->assertOk()->assertSee('Générer les combinaisons');
    $changes = ['name' => 'Sac modifié', 'slug' => 'sac', 'category_uuid' => $parentUuid,
        'sale_unit' => 'pièce', 'description' => 'Description', 'expected_state' => $productState];
    $this->put($base.'/admin/products/'.$productUuid, $changes)->assertRedirect();
    $this->put($base.'/admin/products/'.$productUuid, [...$changes, 'name' => 'Ancien formulaire'])->assertRedirect();
    $this->post($base.'/admin/categories', ['name' => 'Chemises', 'slug' => 'chemises', 'parent_uuid' => $parentUuid])
        ->assertRedirect();
    $this->get($base)->assertOk()->assertSee('Vêtements')->assertSee('Chemises');
    $this->get($base.'/admin/categories?search=Chemises')->assertOk()->assertSee('Chemises')->assertSee('Vêtements');
    tenancy()->end();
    [$childUuid, $parentVersion, $childVersion] = $tenant->run(function () use ($parentUuid) {
        $parent = Category::where('uuid', $parentUuid)->sole();
        $child = Category::where('slug', 'chemises')->sole();

        return [$child->uuid, hash('sha256', json_encode($parent->getRawOriginal(), JSON_THROW_ON_ERROR)), hash('sha256', json_encode($child->getRawOriginal(), JSON_THROW_ON_ERROR))];
    });
    $this->get($base.'/admin/categories/'.$childUuid.'/edit')->assertOk()->assertSee('Modifier la catégorie');
    $this->put($base.'/admin/categories/'.$childUuid, ['name' => 'Chemises et hauts', 'slug' => 'chemises',
        'parent_uuid' => $parentUuid, 'position' => 4, 'is_active' => 0, 'expected_state' => $childVersion])->assertRedirect();
    $this->get($base.'/categories/chemises')->assertNotFound();
    $this->put($base.'/admin/categories/'.$parentUuid, ['name' => 'Vêtements', 'slug' => 'vetements',
        'parent_uuid' => $childUuid, 'position' => 0, 'expected_state' => $parentVersion])->assertRedirect();
    $this->put($base.'/admin/categories/'.$childUuid, ['name' => 'Formulaire périmé', 'slug' => 'chemises',
        'parent_uuid' => $parentUuid, 'position' => 0, 'expected_state' => $childVersion])->assertRedirect();
    $this->post($base.'/admin/categories', ['name' => 'Autre', 'slug' => 'chemises'])->assertRedirect();
    $this->post($base.'/admin/categories', ['name' => 'Autre', 'slug' => 'autre', 'parent_uuid' => (string) Str::uuid()])
        ->assertRedirect();
    $this->get($target)->assertForbidden();
    $publicVariantUuid = $tenant->run(function () use ($owner): string {
        expect(Product::count())->toBe(1)
            ->and(Product::sole()->name)->toBe('Sac modifié')
            ->and(Product::sole()->variants()->sole()->physical_stock)->toBe(0)
            ->and(Product::sole()->variants()->sole()->sale_price)->toBe('100.00');
        expect(Category::where('record_type', 2)->where('slug', 'ete')->count())->toBe(1)
            ->and(Category::where('record_type', 2)->where('slug', 'ete')->sole()->parent_id)->toBeNull()
            ->and(Category::where('record_type', 2)->where('slug', 'ete')->sole()->name)->toBe('Été 2027')
            ->and((bool) Category::where('record_type', 2)->where('slug', 'ete')->sole()->is_active)->toBeFalse();
        expect(Category::where('record_type', 1)->count())->toBe(2);
        expect(Category::where('slug', 'chemises')->sole()->parent?->slug)->toBe('vetements');
        expect(Category::where('slug', 'chemises')->sole()->name)->toBe('Chemises et hauts')
            ->and(Category::where('slug', 'chemises')->sole()->position)->toBe(4)
            ->and((bool) Category::where('slug', 'chemises')->sole()->is_active)->toBeFalse()
            ->and(Category::where('slug', 'vetements')->sole()->parent_id)->toBeNull();
        $local = LocalUser::where('central_user_uuid', $owner->uuid)->sole();
        $product = Product::sole();
        $source = $product->variants()->sole();
        $promotionId = DB::connection('tenant')->table('product_promotions')->insertGetId([
            'uuid' => (string) Str::uuid(), 'product_id' => $product->id, 'variant_id' => $source->id,
            'sales_page_id' => null, 'name' => 'Promotion conservée', 'discount_type' => 1, 'value' => '10.00',
            'minimum_quantity' => 1, 'started_at' => now(), 'ended_at' => null, 'priority' => 1,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $promotionSnapshot = (array) DB::connection('tenant')->table('product_promotions')->where('id', $promotionId)->first();
        $options = app(ProductOptions::class);
        $payload = ['expected_state' => $options->state($product), 'name' => 'Taille', 'display_type' => 1,
            'values' => [['name' => 'M', 'code' => 'm'], ['name' => 'L', 'code' => 'l']],
            'variants' => [$source->uuid => [['sku' => $source->sku, 'price' => '120.00', 'cost' => '50.00', 'is_active' => true], ['sku' => 'SAC-L', 'price' => '130.00', 'cost' => '60.00', 'is_active' => true]]]];
        expect(fn () => $options->add($local, $product->uuid, $payload))->toThrow(ValidationException::class);
        expect(DB::connection('tenant')->table('product_options')->where('product_id', $product->id)->count())->toBe(0);
        $payload['variants'][$source->uuid][0]['sku'] = 'SAC-M';
        $options->add($local, $product->uuid, $payload);
        expect($product->variants()->where('is_active', true)->count())->toBe(2)
            ->and($source->refresh()->is_active)->toBeFalse()
            ->and(DB::connection('tenant')->table('variant_option_values')->where('product_id', $product->id)->count())->toBe(2);
        expect(fn () => $options->add($local, $product->uuid, $payload))->toThrow(ValidationException::class);
        $next = ['expected_state' => $options->state($product), 'name' => 'Couleur', 'display_type' => 2,
            'values' => [['name' => 'Rouge', 'code' => 'red', 'color' => '#FF0000'], ['name' => 'Bleu', 'code' => 'blue', 'color' => '#0000FF']], 'variants' => []];
        foreach ($product->variants()->where('is_active', true)->get() as $variant) {
            $next['variants'][$variant->uuid] = [
                ['sku' => $variant->sku.'-RED', 'price' => '140.00', 'cost' => '65.00', 'is_active' => true],
                ['sku' => $variant->sku.'-BLUE', 'price' => '150.00', 'cost' => '70.00', 'is_active' => true],
            ];
        }
        $options->add($local, $product->uuid, $next);
        expect($product->variants()->where('is_active', true)->count())->toBe(4)
            ->and(DB::connection('tenant')->table('variant_option_values')->where('product_id', $product->id)->count())->toBe(10);
        $power = ['expected_state' => $options->state($product), 'name' => 'Puissance', 'display_type' => 1,
            'values' => [['name' => '5 W', 'code' => '5w'], ['name' => '10 W', 'code' => '10w']], 'variants' => []];
        foreach ($product->variants()->where('is_active', true)->orderBy('uuid')->get() as $variantIndex => $variant) {
            $power['variants'][$variant->uuid] = [
                ['sku' => $variant->sku.'-5W', 'price' => '160.00', 'cost' => '80.00', 'is_active' => $variantIndex !== 0],
                ['sku' => $variant->sku.'-10W', 'price' => '170.00', 'cost' => '85.00', 'is_active' => true],
            ];
        }
        $noneSelected = $power;
        foreach ($noneSelected['variants'] as &$rows) {
            foreach ($rows as &$row) {
                $row['is_active'] = false;
            }
            unset($row);
        }
        unset($rows);
        expect(fn () => $options->add($local, $product->uuid, $noneSelected))->toThrow(ValidationException::class)
            ->and($options->state($product))->toBe($power['expected_state']);
        $options->add($local, $product->uuid, $power);
        expect($product->variants()->where('is_active', true)->count())->toBe(7)
            ->and($product->variants()->where('is_active', false)->count())->toBe(8)
            ->and(DB::connection('tenant')->table('variant_option_values')->where('product_id', $product->id)->count())->toBe(34);
        $sizeAxis = DB::connection('tenant')->table('product_options')->where('product_id', $product->id)
            ->where('record_type', 1)->where('name', 'Taille')->sole();
        $sizeValues = DB::connection('tenant')->table('product_options')->where('parent_id', $sizeAxis->id)
            ->whereNull('deleted_at')->orderBy('position')->get();
        $extensionBases = $options->extensionBases($product, $sizeAxis->uuid);
        $newVariants = [];
        foreach ($extensionBases as $base) {
            $source = ProductVariant::where('uuid', $base['uuid'])->sole();
            $newVariants[$base['uuid']] = ['sku' => $source->sku.'-XL', 'price' => '200.00', 'cost' => '80.00'];
        }
        $activeSizeVariants = DB::connection('tenant')->table('variant_option_values as composition')
            ->join('product_variants as variants', 'variants.id', '=', 'composition.variant_id')
            ->where('composition.value_id', $sizeValues[0]->id)->where('variants.is_active', true)->distinct()->count('variants.id');
        $beforeEdit = $product->variants()->withTrashed()->orderBy('uuid')->get()
            ->mapWithKeys(fn (ProductVariant $variant): array => [$variant->uuid => $variant->getRawOriginal()])->all();
        $options->update($local, $product->uuid, [
            'expected_state' => $options->state($product), 'axis_uuid' => $sizeAxis->uuid,
            'name' => 'Taille', 'display_type' => 3, 'position' => 2,
            'values' => $sizeValues->map(fn (object $value): array => [
                'uuid' => $value->uuid, 'name' => $value->name, 'code' => $value->identity_code, 'color' => $value->color_hex,
            ])->all(),
            'new_values' => [['name' => 'XL', 'code' => 'xl', 'variants' => $newVariants]],
        ]);
        $xl = DB::connection('tenant')->table('product_options')->where('parent_id', $sizeAxis->id)->where('identity_code', 'xl')->sole();
        $xlVariants = DB::connection('tenant')->table('variant_option_values')->where('value_id', $xl->id)->pluck('variant_id');
        expect($product->variants()->where('is_active', true)->count())->toBe(11)
            ->and(DB::connection('tenant')->table('variant_option_values')->whereIn('variant_id', $xlVariants)->count())->toBe(12)
            ->and($product->variants()->withTrashed()->whereIn('uuid', array_keys($beforeEdit))->orderBy('uuid')->get()
                ->mapWithKeys(fn (ProductVariant $variant): array => [$variant->uuid => $variant->getRawOriginal()])->all())->toBe($beforeEdit)
            ->and($product->variants()->whereIn('id', $xlVariants)->pluck('physical_stock')->unique()->all())->toBe([0]);
        app(ProductPublication::class)->change($local, $product->uuid, [
            'action' => 'publish', 'expected_state' => app(ProductEditor::class)->state($product),
        ]);
        $product->refresh();
        $publicProduct = app(PublicCatalog::class)->product($product->uuid, 'DZD');
        $publicOptions = collect($publicProduct['options'])->keyBy('name');
        expect($publicOptions->get('Couleur')['display_type'])->toBe(2)
            ->and($publicOptions->get('Puissance')['display_type'])->toBe(1)
            ->and($publicOptions->get('Taille')['display_type'])->toBe(3)
            ->and($publicOptions->get('Taille')['values'])->toHaveCount(3)
            ->and(collect($publicOptions->get('Taille')['values'])->pluck('name')->all())->toBe(['M', 'L', 'XL'])
            ->and($publicProduct['variants'])->toHaveCount(11)
            ->and(collect($publicProduct['variants'])->every(fn (array $variant): bool => count($variant['option_values']) === 3))->toBeTrue();
        $updatedValues = $sizeValues->slice(1)->map(fn (object $value): array => [
            'uuid' => $value->uuid, 'name' => $value->name, 'code' => $value->identity_code, 'color' => $value->color_hex,
        ])->push(['uuid' => $xl->uuid, 'name' => $xl->name, 'code' => $xl->identity_code, 'color' => $xl->color_hex])->values()->all();
        $options->update($local, $product->uuid, [
            'expected_state' => $options->state($product), 'axis_uuid' => $sizeAxis->uuid,
            'name' => 'Taille', 'display_type' => 3, 'position' => 2, 'values' => $updatedValues,
        ]);
        expect($product->variants()->where('is_active', true)->count())->toBe(11 - $activeSizeVariants)
            ->and($product->variants()->withTrashed()->count())->toBe(19)
            ->and(DB::connection('tenant')->table('product_options')->where('id', $sizeValues[0]->id)->value('deleted_at'))->not->toBeNull()
            ->and(collect(app(PublicCatalog::class)->product($product->uuid, 'DZD')['options'])->keyBy('name')->get('Taille')['values'])->toHaveCount(2);
        $variantEditor = app(ProductVariantEditor::class);
        $toggleVariant = $product->variants()->where('is_active', true)->firstOrFail();
        $newSku = 'SAC-EDIT-'.Str::uuid();
        $variantEditor->update($local, $product->uuid, $toggleVariant->uuid, [
            'expected_state' => $variantEditor->state($toggleVariant), 'sku' => $newSku,
            'sale_price' => $toggleVariant->sale_price, 'unit_cost' => $toggleVariant->unit_cost,
            'is_active' => true,
        ]);
        expect($toggleVariant->refresh()->sku)->toBe($newSku);
        $toggleVariant->forceFill(['used_at' => now()])->save();
        expect(fn () => $variantEditor->update($local, $product->uuid, $toggleVariant->uuid, [
            'expected_state' => $variantEditor->state($toggleVariant), 'sku' => 'SAC-SKU-IMMUTABLE',
            'sale_price' => $toggleVariant->sale_price, 'unit_cost' => $toggleVariant->unit_cost, 'is_active' => true,
        ]))->toThrow(ValidationException::class);
        expect($toggleVariant->refresh()->sku)->toBe($newSku);
        $variantEditor->update($local, $product->uuid, $toggleVariant->uuid, [
            'expected_state' => $variantEditor->state($toggleVariant), 'sale_price' => $toggleVariant->sale_price,
            'unit_cost' => $toggleVariant->unit_cost, 'is_active' => false,
        ]);
        expect($toggleVariant->refresh()->is_active)->toBeFalse()
            ->and($product->variants()->where('is_active', true)->count())->toBe(10 - $activeSizeVariants);
        $variantEditor->update($local, $product->uuid, $toggleVariant->uuid, [
            'expected_state' => $variantEditor->state($toggleVariant), 'sale_price' => $toggleVariant->sale_price,
            'unit_cost' => $toggleVariant->unit_cost, 'is_active' => true,
        ]);
        expect($toggleVariant->refresh()->is_active)->toBeTrue()
            ->and($product->variants()->where('is_active', true)->count())->toBe(11 - $activeSizeVariants);
        expect(TenantAuthorizationMode::individualOnly())->toBeTrue()
            ->and($local->can('shop.roles.view'))->toBeTrue()
            ->and($local->can('shop.permissions.view'))->toBeTrue()
            ->and($local->can('shop.users.view'))->toBeTrue()
            ->and($local->can('shop.profile.update'))->toBeTrue()
            ->and($local->membership_status)->toBe(MembershipStatusEnum::ACTIVE)
            ->and($local->joined_at)->not->toBeNull();
        $local->revokePermissionTo('shop.profile.update');
        foreach (array_keys(TenantPermissionCatalog::ALL) as $permission) {
            $local->revokePermissionTo($permission);
        }
        DB::connection('tenant')->table('tenant_authorization_state')->where('id', 1)->update([
            'individual_only' => false,
            'converted_at' => null,
            'updated_at' => now(),
        ]);
        expect(TenantAuthorizationMode::individualOnly())->toBeFalse();

        expect((array) DB::connection('tenant')->table('product_promotions')->where('id', $promotionId)->first())
            ->toBe($promotionSnapshot);

        return (string) $product->variants()->where('is_active', true)->orderBy('uuid')->value('uuid');
    });

    $this->get($base.'/produits/'.$productUuid)->assertOk()
        ->assertSee('Puissance')->assertSee('Couleur')->assertSee('Taille')
        ->assertSee('aria-label="Puissance"', false)->assertSee('background-color: #FF0000', false);
    $this->get($base.'/produits/'.$productUuid.'/prix?variant='.$publicVariantUuid.'&quantity=2')
        ->assertOk()->assertJsonPath('variant_uuid', $publicVariantUuid)->assertJsonPath('quantity', 2);

    $this->get($base.'/admin')->assertOk()
        ->assertDontSee('Gérer les rôles')
        ->assertDontSee('Voir les permissions')
        ->assertDontSee("Gérer l'équipe", false);

    $tenant->run(function () use ($owner): void {
        $result = app(AuthorizationUpgradeService::class)->apply();
        $local = LocalUser::where('central_user_uuid', $owner->uuid)->sole();

        expect($result['ready'])->toBeTrue()
            ->and(TenantAuthorizationMode::individualOnly())->toBeTrue()
            ->and($local->can('shop.roles.view'))->toBeTrue()
            ->and($local->can('shop.permissions.view'))->toBeTrue()
            ->and($local->can('shop.users.view'))->toBeTrue();
    });

    $this->get($base.'/admin')->assertOk()
        ->assertSee('Gérer les rôles')
        ->assertSee('Voir les permissions')
        ->assertSee("Gérer l'équipe", false);

    $pageUuid = $tenant->run(function () use ($owner): string {
        $actor = LocalUser::where('central_user_uuid', $owner->uuid)->sole();
        $product = Product::sole();
        $templateDefinition = app(LandingPageTemplates::class)->all()['classic'];
        $template = ['template' => 'classic', 'html' => $templateDefinition['html'], 'css' => $templateDefinition['css']];
        $manager = app(LandingPageManager::class);
        $page = $manager->create($actor, [
            'product_uuid' => $product->uuid, 'slug' => 'landing-produit-test', 'title' => 'Présentation publique du produit',
            'meta_title' => 'Produit de démonstration', 'meta_description' => 'Description publique du produit.',
            'indexable' => true, 'content' => $template,
        ]);
        expect($page->page_kind)->toBe(ContentPageKindEnum::SALES)->and($page->revisions()->count())->toBe(1);
        $otherProduct = $product->replicate(['category_record_type']);
        $otherProduct->forceFill(['uuid' => (string) Str::uuid(), 'slug' => 'landing-quota-second-product'])->save();
        try {
            $manager->create($actor, [
                'product_uuid' => $otherProduct->uuid, 'slug' => 'landing-quota-second-product', 'title' => 'Second product', 'content' => $template,
            ]);
            $this->fail('Le quota de pages doit être appliqué avant toute création.');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('quota');
        }
        $otherProduct->delete();
        try {
            $manager->create($actor, [
                'product_uuid' => $product->uuid, 'slug' => 'landing-duplicate', 'title' => 'Doublon', 'content' => $template,
            ]);
            $this->fail('Le quota historique par produit doit refuser une deuxième Landing Page.');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('product_uuid');
        }
        $image = $manager->addImage($actor, $page->uuid, UploadedFile::fake()->image('landing.png'));
        $page = $page->fresh();
        $manager->update($actor, $page->uuid, [
            'expected_version' => $page->version, 'slug' => $page->slug, 'title' => $page->title,
            'meta_title' => $page->meta_title, 'meta_description' => $page->meta_description, 'indexable' => true,
            'content' => ['template' => 'classic',
                'html' => '<section class="lp-image"><img src="/_aydra/landing-media/'.$page->uuid.'/'.$image->uuid.'" alt="Image du produit"></section>'.LandingPageMarkup::FORM_SNIPPET,
                'css' => '.lp-image{max-width:48rem}'],
        ]);
        $page = $page->fresh();
        $manager->publish($actor, $page->uuid, $page->version, true);

        return $page->uuid;
    });
    $this->get($base.'/admin/content-pages/create')->assertOk()->assertSee('Suivant')->assertDontSee('Copier le prompt IA');
    $this->get($base.'/admin/content-pages')->assertOk()->assertSee('Pages de contenu')->assertSee('Conditions de vente')->assertSee('aydra-tenant-sidebar', false);
    $this->get($base.'/admin/content-pages/'.$pageUuid.'/edit')->assertOk()->assertSee('Enregistrer le brouillon')->assertSee('aydra-tenant-sidebar', false);
    $this->get($base.'/pages/landing-produit-test')->assertOk()->assertSee('Préparer votre commande')
        ->assertSee('Taille')->assertSee('Image du produit')->assertSee('id="aydra-order-form"', false)
        ->assertSee('data-stock-status', false)->assertDontSee('data-product-gallery', false)->assertDontSee('Conditions de vente')->assertDontSee('Ajouter au panier')->assertDontSee('aria-label="Navigation principale"', false);
    $this->get($base.'/pages/landing-produit-test?utm_source=facebook&fbclid=test')->assertOk()->assertSee('data-landing-page', false);
    $this->get($base.'/admin/content-pages/sales-terms')->assertOk()->assertSee('Conditions de vente');
    $imageUuid = $tenant->run(fn (): string => Media::where('model_id', ContentPage::where('uuid', $pageUuid)->value('id'))
        ->where('collection_name', 'landing-page')->sole()->uuid);
    $tenant->run(function () use ($pageUuid, $imageUuid): void {
        $page = ContentPage::where('uuid', $pageUuid)->sole();
        $image = Media::where('uuid', $imageUuid)->where('model_type', $page->getMorphClass())->where('model_id', $page->id)
            ->where('collection_name', 'landing-page')->sole();
        expect($page->is_published)->toBeTrue()
            ->and($page->published_at)->not->toBeNull()
            ->and($page->content['html'])->toContain($imageUuid)
            ->and($image->visibility)->toBe(MediaVisibilityEnum::PUBLIC->value)
            ->and($image->disk)->toBe('local')
            ->and(Storage::disk('local')->exists($image->storage_key))->toBeTrue()
            ->and(hash_file('sha256', Storage::disk('local')->path($image->storage_key)))->toBe($image->file_hash)
            ->and(mime_content_type(Storage::disk('local')->path($image->storage_key)))->toBe($image->mime_type);
    });
    $this->get($base.'/_aydra/landing-media/'.$pageUuid.'/'.$imageUuid)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $imagePath = '/_aydra/landing-media/'.$pageUuid.'/'.$imageUuid;
    $reference = $tenant->run(function () use ($pageUuid, $imageUuid, $imagePath): string {
        $page = ContentPage::where('uuid', $pageUuid)->sole();
        $image = Media::where('uuid', $imageUuid)->sole();
        $reference = LandingPageMarkup::imageReference($page, $image);
        $markup = app(LandingPageMarkup::class);
        $content = ['template' => 'blank', 'html' => '<img src="'.$reference.'" alt="Test">'.LandingPageMarkup::FORM_SNIPPET, 'css' => ''];
        expect($markup->validate($content, $page)['html'])->toContain($imagePath)->not->toContain($reference);
        $content['html'] = str_replace($reference, 'AYDRA_IMAGE_'.str_repeat('0', 64), $content['html']);
        expect(fn () => $markup->validate($content, $page))->toThrow(ValidationException::class);
        return $reference;
    });
    $this->get($base.'/admin/content-pages/'.$pageUuid.'/edit')->assertOk()->assertSee($reference)->assertSee('DONNÉES PRODUIT');
    $this->get($base.'/pages/landing-produit-test')->assertOk()->assertSee('property="og:image"', false)->assertSee($imagePath, false)
        ->assertDontSee('data-product-gallery', false);
    $editPath = $base.'/admin/content-pages/'.$pageUuid.'/edit';
    $uploadPath = $base.'/admin/content-pages/'.$pageUuid.'/images';
    $this->get($editPath)->assertOk()->assertSee('Copier le prompt IA')->assertSee($imagePath, false)
        ->assertSee('name="images[]"', false)->assertSee('Retirer l’image')->assertDontSee('Archiver l’image');
    $beforeBatch = $tenant->run(fn (): int => ContentPage::where('uuid', $pageUuid)->sole()->version);
    $this->post($uploadPath, ['images' => [
        UploadedFile::fake()->image('annonce-a.png'),
        UploadedFile::fake()->image('annonce-b.png'),
    ]])->assertRedirect();
    [$unusedUuids, $batchVersion] = $tenant->run(function () use ($pageUuid, $beforeBatch): array {
        $page = ContentPage::where('uuid', $pageUuid)->sole();
        $images = Media::where('model_type', $page->getMorphClass())->where('model_id', $page->id)
            ->where('collection_name', 'landing-page')->whereIn('original_name', ['annonce-a.png', 'annonce-b.png'])->get();
        expect($images)->toHaveCount(2)->and($page->version)->toBe($beforeBatch + 1);
        foreach ($images as $image) {
            expect(Storage::disk('local')->exists($image->storage_key))->toBeTrue();
        }

        return [$images->pluck('uuid')->all(), $page->version];
    });
    foreach ($unusedUuids as $unusedUuid) {
        $this->get($editPath)->assertOk()->assertSee('/_aydra/landing-media/'.$pageUuid.'/'.$unusedUuid, false);
    }
    // A mixed batch must not partially remove anything when one image is still referenced.
    $this->deleteJson($uploadPath, ['expected_version' => $batchVersion, 'media' => [$imageUuid, ...$unusedUuids]])
        ->assertUnprocessable()->assertJsonValidationErrors('image');
    $tenant->run(function () use ($pageUuid, $batchVersion, $unusedUuids): void {
        expect(ContentPage::where('uuid', $pageUuid)->sole()->version)->toBe($batchVersion)
            ->and(Media::whereIn('uuid', $unusedUuids)->count())->toBe(2);
    });
    $this->deleteJson($uploadPath, ['expected_version' => $batchVersion - 1, 'media' => $unusedUuids])
        ->assertUnprocessable()->assertJsonValidationErrors('expected_version');
    $this->delete($uploadPath, ['expected_version' => $batchVersion, 'media' => $unusedUuids])->assertRedirect();
    $tenant->run(function () use ($pageUuid, $batchVersion, $unusedUuids): void {
        expect(ContentPage::where('uuid', $pageUuid)->sole()->version)->toBe($batchVersion + 1)
            ->and(Media::whereIn('uuid', $unusedUuids)->count())->toBe(0);
        foreach (Media::onlyTrashed()->whereIn('uuid', $unusedUuids)->get() as $image) {
            expect(Storage::disk('local')->exists($image->storage_key))->toBeTrue();
        }
        expect(Media::onlyTrashed()->whereIn('uuid', $unusedUuids)->count())->toBe(2);
    });
    $this->get($editPath)->assertOk()->assertDontSee('/_aydra/landing-media/'.$pageUuid.'/'.$unusedUuids[0], false);
    $this->get($base.'/_aydra/landing-media/'.$pageUuid.'/'.$unusedUuids[0])->assertNotFound();
    $this->get($base.'/_aydra/landing-media/'.$pageUuid.'/'.$imageUuid)->assertOk();

    $draftVersion = $tenant->run(function () use ($owner, $pageUuid): int {
        $actor = LocalUser::where('central_user_uuid', $owner->uuid)->sole();
        $manager = app(LandingPageManager::class);
        $page = ContentPage::where('uuid', $pageUuid)->sole();
        $manager->addUrl($actor, $page->uuid, $page->version, 'landing-produit-alias');
        $page = $page->fresh();
        expect(fn () => $manager->addUrl($actor, $page->uuid, $page->version, 'landing-another-alias'))
            ->toThrow(ValidationException::class);
        try {
            $manager->addUrl($actor, $page->uuid, $page->version, 'landing-produit-alias');
            $this->fail('Une URL déjà utilisée doit être refusée.');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('slug');
        }
        $manager->update($actor, $page->uuid, [
            'expected_version' => $page->version, 'slug' => 'landing-produit-revise', 'title' => 'Titre brouillon non publié',
            'meta_title' => 'SEO brouillon', 'meta_description' => 'Description brouillon.', 'indexable' => false,
            'content' => ['template' => 'classic',
                'html' => '<section class="lp-intro"><h2 class="lp-title">Contenu brouillon</h2><a class="lp-cta" href="#aydra-order-form">Voir les options</a></section>'.LandingPageMarkup::FORM_SNIPPET,
                'css' => '.lp-intro{display:grid;grid-template-columns:repeat(auto-fit,minmax(12rem,1fr));color:#172554}@media (max-width:600px){.lp-intro{grid-template-columns:1fr}}'],
        ]);
        $page = $page->fresh();
        expect($page->slug)->toBe('landing-produit-test')->and($page->title)->toBe('Présentation publique du produit')
            ->and($page->content['draft']['slug'])->toBe('landing-produit-revise');
        expect(fn () => $manager->update($actor, $page->uuid, [
            'expected_version' => $page->version, 'slug' => 'landing-produit-revise', 'title' => 'XSS',
            'content' => ['template' => 'classic', 'html' => '<script>alert(1)</script>'.LandingPageMarkup::FORM_SNIPPET, 'css' => ''],
        ]))->toThrow(ValidationException::class);

        return $page->version;
    });
    $this->get($base.'/pages/landing-produit-test')->assertOk()->assertDontSee('Contenu brouillon');
    $this->get($base.'/pages/landing-produit-revise')->assertNotFound();
    $this->get($base.'/admin/content-pages/'.$pageUuid.'/preview')->assertOk()->assertSee('Contenu brouillon')->assertSee('noindex,nofollow')->assertSee('href="#aydra-order-form"', false)->assertSee('.aydra-landing-content .lp-intro', false);
    $tenant->run(function () use ($owner, $pageUuid, $draftVersion): void {
        $actor = LocalUser::where('central_user_uuid', $owner->uuid)->sole();
        $manager = app(LandingPageManager::class);
        $page = ContentPage::where('uuid', $pageUuid)->sole();
        $manager->removeUrl($actor, $pageUuid, $page->additionalUrls()->where('slug', 'landing-produit-alias')->value('uuid'), $page->version);
        $page = $page->fresh();
        expect($page->version)->toBe($draftVersion + 1);
        $manager->publish($actor, $pageUuid, $page->version, true);
        expect($page->revisions()->count())->toBeGreaterThanOrEqual(6);
    });
    $this->get($base.'/pages/landing-produit-revise')->assertOk()->assertSee('Titre brouillon non publié')->assertSee('Préparer votre commande');
    $this->get($base.'/pages/landing-produit-test')->assertOk()->assertSee('Titre brouillon non publié');
    // Prepare independent immutable offers before assigning any subscription.
    $makeLandingPlan = function (string $name, ?int $pages, int $urls, ?int $perProduct = 1, bool $active = true) use ($plan): Plan {
        $target = Plan::factory()->create(['name' => $name, 'is_active' => true,
            'monthly_price' => '0.00', 'annual_price' => '0.00']);
        $limits = [Feature::where('code', Feature::LANDING_PAGES_CODE)->sole()->id => $pages,
            Feature::where('code', Feature::LANDING_PAGE_URLS_CODE)->sole()->id => $urls];
        foreach ($plan->features()->get() as $grant) {
            PlanFeature::factory()->create(['plan_id' => $target->id, 'feature_id' => $grant->feature_id,
                'limit' => array_key_exists($grant->feature_id, $limits) ? $limits[$grant->feature_id] : $grant->limit, 'is_active' => $grant->is_active]);
        }

        PlanFeature::factory()->create(['plan_id' => $target->id,
            'feature_id' => Feature::where('code', Feature::LANDING_PAGES_PER_PRODUCT_CODE)->sole()->id,
            'limit' => $perProduct, 'is_active' => $active]);

        return $target;
    };
    $oneUrlPlan = $makeLandingPlan('Landing one URL test', 1, 1);
    $noPagePlan = $makeLandingPlan('Landing zero pages test', 0, 2);
    $switchLandingPlan = function (Plan $target) use ($owner): void {
        Plan::where('is_default', true)->update(['is_default' => null]);
        $target->refresh()->forceFill(['is_default' => true])->save();
        expect($target->fresh()->is_default)->toBeTrue();
        expect(app(DefaultSubscription::class)->ensure($owner)->plan_id)->toBe($target->id);
    };
    $switchLandingPlan($oneUrlPlan);
    $this->get($base.'/pages/landing-produit-revise')->assertOk();
    $this->get($base.'/pages/landing-produit-test')->assertNotFound();
    $tenant->run(function () use ($pageUuid): void {
        $page = ContentPage::where('uuid', $pageUuid)->sole();
        expect($page->is_published)->toBeTrue()->and($page->additionalUrls()->count())->toBe(1);
    });
    $switchLandingPlan($noPagePlan);
    $this->get($base.'/pages/landing-produit-revise')->assertNotFound();
    $switchLandingPlan($plan);
    $this->get($base.'/pages/landing-produit-revise')->assertOk();

    // Independent page quota: global unlimited, product-specific finite, zero and unlimited.
    $twoProductPages = $makeLandingPlan('Landing two pages per product', null, 2, 2);
    $oneProductPage = $makeLandingPlan('Landing one page per product', null, 2, 1);
    $zeroProductPages = $makeLandingPlan('Landing zero pages per product', null, 2, 0);
    $inactiveProductPages = $makeLandingPlan('Landing disabled product grant', null, 2, null, false);
    $unlimitedProductPages = $makeLandingPlan('Landing unlimited pages per product', null, 2, null);
    $switchLandingPlan($twoProductPages);
    $secondUuid = $tenant->run(function () use ($owner, $productUuid, $pageUuid, $imageUuid): string {
        $manager = app(LandingPageManager::class);
        $actor = LocalUser::where('central_user_uuid', $owner->uuid)->sole();
        $data = ['product_uuid' => $productUuid, 'slug' => 'landing-produit-deux',
            'title' => 'Deuxième annonce indépendante',
            'content' => ['template' => 'classic', 'html' => '<h2 class="lp-title">Deuxième annonce</h2>'.LandingPageMarkup::FORM_SNIPPET, 'css' => '']];
        $second = $manager->create($actor, $data);
        expect(fn () => $manager->update($actor, $second->uuid, [
            'expected_version' => $second->version, 'title' => $second->title, 'slug' => $second->slug,
            'content' => ['template' => 'classic',
                'html' => '<img class="lp-image" src="/_aydra/landing-media/'.$pageUuid.'/'.$imageUuid.'" alt="Autre page">'.LandingPageMarkup::FORM_SNIPPET,
                'css' => ''],
        ]))->toThrow(ValidationException::class);
        expect(fn () => $manager->removeImages($actor, $second->uuid, [$imageUuid], $second->version))
            ->toThrow(HttpException::class);
        $second = $manager->publish($actor, $second->uuid, $second->version, true);
        expect($manager->quotaSummary()['pages_per_product'])->toBe(2);
        try {
            $manager->create($actor, array_replace($data, ['slug' => 'landing-produit-trois']));
            $this->fail('Le quota par produit de deux pages doit être appliqué.');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('product_uuid');
        }

        return $second->uuid;
    });
    $this->get($base.'/pages/landing-produit-revise')->assertOk();
    $this->get($base.'/pages/landing-produit-deux')->assertOk()->assertSee('Deuxième annonce')->assertDontSee($imagePath, false)->assertDontSee('data-product-gallery', false);
    $tenant->run(function () use ($owner, $pageUuid, $imageUuid): void {
        $actor = LocalUser::where('central_user_uuid', $owner->uuid)->sole();
        $page = ContentPage::where('uuid', $pageUuid)->sole();
        app(LandingPageManager::class)->removeImage($actor, $pageUuid, $imageUuid, $page->version);
        $image = Media::onlyTrashed()->where('uuid', $imageUuid)->sole();
        expect(Storage::disk('local')->exists($image->storage_key))->toBeTrue();
        expect($page->revisions()->get()->contains(fn ($revision) => str_contains((string) ($revision->snapshot['content']['html'] ?? ''), $imageUuid)))->toBeTrue();
    });
    $this->get($base.'/_aydra/landing-media/'.$pageUuid.'/'.$imageUuid)->assertNotFound();
    $switchLandingPlan($oneProductPage);
    $this->get($base.'/pages/landing-produit-revise')->assertOk();
    $this->get($base.'/pages/landing-produit-deux')->assertNotFound();
    $switchLandingPlan($zeroProductPages);
    $this->get($base.'/pages/landing-produit-revise')->assertNotFound();
    $switchLandingPlan($inactiveProductPages);
    $this->get($base.'/pages/landing-produit-revise')->assertNotFound();
    $switchLandingPlan($unlimitedProductPages);
    $this->get($base.'/pages/landing-produit-deux')->assertOk();
    $thirdUuid = $tenant->run(function () use ($owner, $productUuid): string {
        $manager = app(LandingPageManager::class);
        $actor = LocalUser::where('central_user_uuid', $owner->uuid)->sole();
        expect($manager->quotaSummary()['pages_per_product'])->toBeNull();
        $third = $manager->create($actor, ['product_uuid' => $productUuid, 'slug' => 'landing-produit-trois',
            'title' => 'Troisième annonce',
            'content' => ['template' => 'classic', 'html' => LandingPageMarkup::FORM_SNIPPET, 'css' => '']]);
        $manager->archive($actor, $third->uuid, $third->version);

        return $third->uuid;
    });
    $switchLandingPlan($twoProductPages);
    $tenant->run(function () use ($owner, $secondUuid, $thirdUuid): void {
        $manager = app(LandingPageManager::class);
        $actor = LocalUser::where('central_user_uuid', $owner->uuid)->sole();
        $third = ContentPage::withTrashed()->where('uuid', $thirdUuid)->sole();
        expect($third->trashed())->toBeTrue();
        expect(fn () => $manager->restore($actor, $thirdUuid, $third->version))->toThrow(ValidationException::class);
        $second = ContentPage::where('uuid', $secondUuid)->sole();
        $manager->archive($actor, $secondUuid, $second->version);
        $restored = $manager->restore($actor, $thirdUuid, $third->version);
        expect($restored->is_published)->toBeFalse()->and($restored->trashed())->toBeFalse();
        $manager->archive($actor, $thirdUuid, $restored->version);
    });
    $switchLandingPlan($plan);

    $termsBefore = $tenant->run(fn (): int => DB::connection('tenant')->table('sales_terms_acceptances')->count());
    $ordersBefore = $tenant->run(fn (): int => DB::connection('tenant')->table('orders')->count());
    $tenant->run(function () use ($owner): void {
        $actor = LocalUser::where('central_user_uuid', $owner->uuid)->sole();
        $manager = app(LandingPageManager::class);
        $terms = $manager->saveSalesTerms($actor, ['text' => 'Première version des conditions de vente.']);
        $actor->revokePermissionTo('shop.storefront.publish');
        $terms = $manager->saveSalesTerms($actor, ['expected_version' => $terms->version, 'text' => 'Brouillon modifiable sans droit de publication.']);
        expect($terms->content['draft_text'])->toBe('Brouillon modifiable sans droit de publication.');
        expect(fn () => $manager->publishSalesTerms($actor, $terms->version, true))->toThrow(HttpException::class);
        $actor->givePermissionTo('shop.storefront.publish');
        $terms = $manager->publishSalesTerms($actor, $terms->version, true);
        $manager->saveSalesTerms($actor, ['expected_version' => $terms->version, 'text' => 'Nouvelle version en brouillon.']);
        expect($manager->salesTerms()?->content['text'])->toBe('Brouillon modifiable sans droit de publication.');
        $terms = ContentPage::where('page_kind', ContentPageKindEnum::CONTENT)->where('type', 'sales-terms')->sole();
        $manager->publishSalesTerms($actor, $terms->version, true);
    });
    $this->get($base.'/conditions-de-vente')->assertOk()->assertSee('Nouvelle version en brouillon.');
    $this->get($base.'/produits/'.$productUuid)->assertOk()->assertSee('Conditions de vente applicables')->assertSee('Ajouter au panier')->assertSee('data-product-gallery', false)->assertDontSee('data-stock-status', false);
    $this->get($base.'/pages/landing-produit-revise')->assertOk()->assertDontSee('Conditions de vente')->assertSee('id="aydra-order-form"', false);
    $expectedStock = $tenant->run(function () use ($publicVariantUuid): int {
        $variant = ProductVariant::where('uuid', $publicVariantUuid)->sole();

        return max(0, (int) $variant->physical_stock - (int) $variant->reserved_stock);
    });
    $this->get($base.'/produits/'.$productUuid.'/prix?variant='.$publicVariantUuid.'&quantity=2&availability=1')
        ->assertOk()->assertJsonPath('variant_uuid', $publicVariantUuid)->assertJsonPath('available_stock', $expectedStock);
    $this->assertSame($termsBefore, $tenant->run(fn (): int => DB::connection('tenant')->table('sales_terms_acceptances')->count()));
    $this->assertSame($ordersBefore, $tenant->run(fn (): int => DB::connection('tenant')->table('orders')->count()));

    $tenant->run(function () use ($owner): void {
        $local = LocalUser::where('central_user_uuid', $owner->uuid)->sole();
        $local->revokePermissionTo('shop.roles.view');
        $service = app(OwnerLoginService::class);
        $service->accept($owner->uuid, tenant()->uuid, hash('sha256', $owner->email));

        expect($local->fresh()->can('shop.roles.view'))->toBeFalse()
            ->and($local->fresh()->can('shop.permissions.view'))->toBeTrue();
    });

    $this->get($base.'/admin')->assertOk()
        ->assertDontSee('Gérer les rôles')
        ->assertSee('Voir les permissions')
        ->assertSee("Gérer l'équipe", false);
    $tenant->run(fn () => Product::sole()->forceFill(['quota_disabled_at' => now()])->save());
    $plan->refresh()->forceFill(['is_default' => null])->save();
    app(DefaultSubscription::class)->ensure($owner);
    expect(DB::table('merchant_quota_choices')->where('user_id', $owner->id)->exists())->toBeTrue();
    $this->get($base.'/admin')->assertStatus(303)->assertRedirect(route('owner.quota-choices.show'));
    confirmQuotaFixture($owner, [$tenant->uuid]);
    $effectivePlanId = app(DefaultSubscription::class)->ensure($owner)->plan_id;
    expect(DB::table('merchant_quota_choices')->where('user_id', $owner->id)->exists())->toBeFalse()
        ->and($effectivePlanId)->toBe(app(FreePlanCatalog::class)->current()->id)
        ->and($effectivePlanId)->not->toBe($plan->id)
        ->and($tenant->run(fn () => LocalUser::where('uuid', $collaboratorUuid)->sole()->quota_disabled_at))->not->toBeNull();
    $this->get($base.'/admin')->assertOk()
        ->assertDontSee('Personnel')->assertDontSee('Voir les permissions')->assertDontSee("Gérer l'équipe", false);
    $this->get($base.'/admin/permissions')->assertForbidden();

    $shopLogout = $this->post($base.'/logout')->assertRedirect()->headers->get('Location');
    expect($shopLogout)->toStartWith(rtrim(config('app.url'), '/').'/boutiques/deconnexion/');
    $this->get($shopLogout)->assertRedirect(route('login'));
    $centralLogin = $this->get($entry)->assertRedirect()->headers->get('Location');
    expect(parse_url($centralLogin, PHP_URL_PATH))->toBe('/login');
    $this->get($base.'/login')->assertOk();

    $other = User::factory()->create(['legal_verified_by_id' => $admin->id, 'legal_verification_status' => VerificationStatusEnum::VERIFIED,
        'legal_verified_at' => now(), 'legal_profile_version' => 1]);
    $this->actingAs($other, 'central')->get($access)->assertForbidden();
    $this->travel(2)->minutes();
    expect(URL::hasValidSignature(Request::create($target), absolute: false))->toBeFalse();
    $this->get($target)->assertRedirect($base.'/login');
});

<?php

require_once dirname(__DIR__, 2).'/Support/QuotaChoiceFixtures.php';

use App\Enums\Central\Tenants\StatusEnum as TenantStatus;
use App\Enums\Tenant\Users\MembershipStatusEnum;
use App\Enums\VerificationStatusEnum;
use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Catalog\Tag;
use App\Models\Tenant\Products\Product;
use App\Models\Tenant\Storefront\Appearance;
use App\Models\Tenant\Users\User as LocalUser;
use App\Models\User;
use App\Services\Central\Plans\FreePlanCatalog;
use App\Services\Central\Subscriptions\DefaultSubscription;
use App\Services\Tenant\Auth\OwnerLoginService;
use App\Services\Tenant\Authorization\AuthorizationUpgradeService;
use App\Services\Tenant\Authorization\TenantAuthorizationMode;
use App\Services\Tenant\Authorization\TenantPermissionCatalog;
use App\Services\Tenant\Products\ProductOptions;
use Database\Factories\Central\DomainFactory;
use Database\Seeders\Central\FreePlanSeeder;
use Database\Seeders\Central\ProductQuotaFeatureSeeder;
use Database\Seeders\Central\TenantTeamQuotaFeatureSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
    $plan = Plan::factory()->create(['name' => 'roles Free', 'is_active' => true,
        'monthly_price' => '0.00', 'annual_price' => '0.00']);
    foreach ([Feature::SHOPS_CODE => 2, Feature::TEAM_CUSTOM_ROLES_CODE => 3, Feature::TEAM_MEMBERS_CODE => 2] as $code => $limit) {
        PlanFeature::factory()->create(['plan_id' => $plan->id,
            'feature_id' => Feature::where('code', $code)->sole()->id, 'limit' => $limit, 'is_active' => true]);
    }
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
    $cookieName = 'aydra_tenant_'.$tenant->id;
    $this->get($base.'/auth/owner/start')->assertForbidden();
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
    $this->get($base.'/admin/products/'.$productUuid.'/options')->assertOk()->assertSee('Créer l’option et les variantes');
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
    $tenant->run(function () use ($owner): void {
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
        $options = app(ProductOptions::class);
        $payload = ['expected_state' => $options->state($product), 'name' => 'Taille', 'display_type' => 1,
            'values' => [['name' => 'M', 'code' => 'm'], ['name' => 'L', 'code' => 'l']],
            'variants' => [$source->uuid => [['sku' => $source->sku, 'price' => '120.00', 'cost' => '50.00'], ['sku' => 'SAC-L', 'price' => '130.00', 'cost' => '60.00']]]];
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
                ['sku' => $variant->sku.'-RED', 'price' => '140.00', 'cost' => '65.00'],
                ['sku' => $variant->sku.'-BLUE', 'price' => '150.00', 'cost' => '70.00'],
            ];
        }
        $options->add($local, $product->uuid, $next);
        expect($product->variants()->where('is_active', true)->count())->toBe(4)
            ->and(DB::connection('tenant')->table('variant_option_values')->where('product_id', $product->id)->count())->toBe(10);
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
    });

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
    $plan->forceFill(['is_default' => null])->save();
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

    $other = User::factory()->create(['legal_verified_by_id' => $admin->id, 'legal_verification_status' => VerificationStatusEnum::VERIFIED,
        'legal_verified_at' => now(), 'legal_profile_version' => 1]);
    $this->actingAs($other, 'central')->get($access)->assertForbidden();
    $this->travel(2)->minutes();
    expect(URL::hasValidSignature(Request::create($target), absolute: false))->toBeFalse();
    $this->get($target)->assertForbidden();
});

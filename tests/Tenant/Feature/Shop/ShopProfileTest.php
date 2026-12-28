<?php

use App\Enums\Tenant\Users\MembershipStatusEnum;
use App\Enums\Tenant\Users\StatusEnum;
use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Audit\Activity;
use App\Models\Tenant\Catalog\Category;
use App\Models\Tenant\Media\Media;
use App\Models\Tenant\Permissions\Permission;
use App\Models\Tenant\Shop\Shop;
use App\Models\Tenant\Shop\ShopAddress;
use App\Models\Tenant\Storefront\Appearance;
use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantPermissionCatalog;
use App\Services\Tenant\Shop\ShopAddressService;
use App\Services\Tenant\Shop\ShopProfileCatalog;
use App\Services\Tenant\Shop\ShopProfileService;
use App\Services\Tenant\Shop\ShopSocialLinkService;
use App\Services\Tenant\Storefront\AppearanceMediaService;
use App\Services\Tenant\Storefront\AppearancePublicationService;
use App\Services\Tenant\Storefront\AppearanceService;
use App\Services\Tenant\Storefront\TemplateRegistry;
use Database\Seeders\Tenant\ShopProfilePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

require_once __DIR__.'/../../../Support/ShopProfileFixtures.php';

beforeEach(function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
});

afterEach(function (): void {
    tenancy()->end();
    foreach (Tenant::withTrashed()->get() as $tenant) {
        TestCase::dropIsolatedMysqlDatabase($tenant->database()->getName());
    }
});

function profileEditor(): User
{
    app(ShopProfilePermissionSeeder::class)->run();
    $actor = User::factory()->create([
        'status' => StatusEnum::ACTIVE,
        'membership_status' => MembershipStatusEnum::ACTIVE,
        'joined_at' => now(), 'email_verified_at' => now(),
    ]);
    $actor->givePermissionTo(Permission::findByName('shop.profile.view', 'tenant'));
    $actor->givePermissionTo(Permission::findByName('shop.profile.update', 'tenant'));

    return $actor;
}

/** @return array<string, mixed> */
function profilePayload(Shop $shop): array
{
    return [
        'expected_state' => app(ShopProfileService::class)->token($shop),
        'description' => $shop->description, 'about' => $shop->about,
        'business_type' => $shop->business_type,
        'contact_email' => $shop->contact_email,
        'contact_phone' => $shop->contact_phone,
        'contact_whatsapp' => $shop->contact_whatsapp,
        'locale' => $shop->locale, 'timezone' => $shop->timezone,
        'theme_code' => $shop->theme_code, 'colors' => $shop->colors,
        'cart_lifetime_days' => $shop->cart_lifetime_days,
    ];
}

test('combined storefront changes never cross shop databases or media', function (): void {
    Storage::fake('local');
    $geography = shopProfileGeography();
    $first = Tenant::factory()->create();
    $second = Tenant::factory()->create();
    $prepare = function (string $label) use ($geography): array {
        $actor = profileEditor();
        TenantPermissionCatalog::seed();
        DB::table('tenant_authorization_state')->where('id', 1)->update(['individual_only' => true]);
        $actor->givePermissionTo(['shop.branding.update', 'shop.addresses.create', 'shop.social-links.create',
            'shop.storefront.publish', 'shop.storefront.content.update', 'shop.storefront.media.update',
            'shop.storefront.templates.update', 'shop.storefront.header.update', 'shop.storefront.footer.update']);
        $shop = Shop::sole();
        $profile = app(ShopProfileService::class);
        $payload = profilePayload($shop);
        $payload['contact_email'] = strtolower($label).'@example.test';
        $profile->update($actor, $payload, UploadedFile::fake()->image('logo.png'), UploadedFile::fake()->image('icon.png'));
        $addressService = app(ShopAddressService::class);
        $addressService->save($actor, [...$geography, 'label' => $label, 'address' => 'Adresse '.$label,
            'position' => 0, 'visible' => true, 'is_primary' => true,
            'opening_hours' => ['mon' => [['opens_at' => '09:00', 'closes_at' => '17:00', 'closes_next_day' => false]]]]);
        $address = ShopAddress::sole();
        app(ShopSocialLinkService::class)->save($actor, ['label' => $label,
            'network' => 'Instagram', 'url' => 'https://example.test/'.strtolower($label),
            'address_uuid' => $address->uuid, 'position' => 0, 'visible' => true]);
        $category = new Category;
        $category->forceFill(['record_type' => 1, 'name' => $label, 'slug' => strtolower($label), 'position' => 0, 'is_active' => true])->save();
        $appearance = app(AppearanceService::class);
        $appearance->initialize();
        $publication = app(AppearancePublicationService::class);
        $publication->publishPage($actor, 1, 1, null, 'Titre '.$label, 'Texte '.$label, [], [UploadedFile::fake()->image('page.png')]);
        $templates = $label === 'BoutiqueA'
            ? ['home_template' => 'contrast', 'category_override' => 'minimal', 'header_template' => 'editorial', 'footer_template' => 'contrast']
            : ['home_template' => 'minimal', 'category_override' => 'contrast', 'header_template' => 'classic', 'footer_template' => 'editorial'];
        foreach ($templates as $field => $template) {
            $version = Appearance::where('state', 1)->sole()->version;
            $publication->applyTemplate($actor, $version, $version, $field, $template, $field === 'category_override' ? $category->uuid : null);
        }
        $page = Appearance::where('state', 2)->sole()->pages()->whereNull('category_id')->sole();
        $media = $page->images()->with('media')->sole()->media;

        return ['actor' => $actor, 'category' => $category->uuid, 'page' => $page->uuid, 'media' => $media->uuid,
            'profile' => app(ShopProfileCatalog::class)->publicProfile(), 'home' => $appearance->published(),
            'images' => $appearance->publishedImages(), 'category_config' => $appearance->published($category->id)];
    };
    $b = $second->run(fn (): array => $prepare('BoutiqueB'));
    $a = $first->run(fn (): array => $prepare('BoutiqueA'));
    expect($a['profile']['contact_email'])->toBe('boutiquea@example.test')
        ->and($a['home']['title'])->toBe('Titre BoutiqueA')
        ->and($a['category_config']['page'])->toBe('minimal')
        ->and($a['home']['header'])->not->toBe($b['home']['header'])
        ->and($a['home']['footer'])->not->toBe($b['home']['footer'])
        ->and($a['home']['page'])->not->toBe($b['home']['page']);
    $second->run(function () use ($a, $b): void {
        $appearance = app(AppearanceService::class);
        $category = Category::where('uuid', $b['category'])->sole();
        expect(app(ShopProfileCatalog::class)->publicProfile())->toEqual($b['profile'])
            ->and($appearance->published())->toEqual($b['home'])
            ->and($appearance->publishedImages())->toEqual($b['images'])
            ->and($appearance->published($category->id))->toEqual($b['category_config']);
        expect(fn () => app(AppearanceMediaService::class)->publishedImage($a['page'], $a['media']))
            ->toThrow(ModelNotFoundException::class);
        expect(fn () => app(AppearancePublicationService::class)
            ->applyTemplate($b['actor'], 6, 6, 'category_override', 'classic', $a['category']))
            ->toThrow(ModelNotFoundException::class);
    });
});

test('classic templates resolve only within registered families', function (): void {
    $registry = app(TemplateRegistry::class);
    foreach (['header', 'footer', 'home', 'category'] as $family) {
        $template = $registry->resolve($family, 'classic');
        expect($template['family'])->toBe($family)->and($template['version'])->toBe(1)
            ->and(view()->exists($template['view']))->toBeTrue();
    }
    expect(fn () => $registry->resolve('home', '../headers/classic'))->toThrow(ValidationException::class);
    expect(fn () => $registry->resolve('unknown', 'classic'))->toThrow(ValidationException::class);
});

test('classic category template renders an empty category without unsafe links', function (): void {
    $this->withoutVite();
    $this->view('storefront.layouts.app', [
        'family' => 'category', 'templates' => [],
        'data' => ['profile' => ['shop_name' => 'Boutique', 'locale' => 'fr'],
            'category' => ['name' => '<script>'], 'categories' => [], 'images' => [], 'products' => []],
    ])->assertSee("Aucun produit dans cette catégorie pour l'instant.", false)
        ->assertSee('&lt;script&gt;', false)->assertDontSee('<script>', false);
});

test('public home displays the shop name and available public contact details without a logo', function (): void {
    $profile = [
        'locale' => 'fr', 'shop_name' => '<Boutique>', 'logo_url' => null,
        'description' => null, 'contact_email' => 'shop@example.test',
        'contact_phone' => null, 'contact_whatsapp' => null,
        'addresses' => [['label' => 'Magasin', 'payload' => ['address' => 'Adresse publique']]],
        'social_links' => [
            ['label' => 'Lien sûr', 'payload' => ['url' => 'https://example.test']],
            ['label' => 'Lien interdit', 'payload' => ['url' => 'javascript:alert(1)']],
        ],
    ];

    $this->view('storefront.home', ['profile' => $profile])
        ->assertSee('Bienvenue dans &lt;Boutique&gt;', false)
        ->assertSee('shop@example.test')
        ->assertSee('Adresse publique')
        ->assertSee('Lien sûr')
        ->assertDontSee('Lien interdit')
        ->assertDontSee('<Boutique>', false)
        ->assertDontSee('alt="Logo de', false);
});

test('shop profile is isolated; name stays central and public cache changes only after commit', function (): void {
    $first = Tenant::factory()->create();
    $second = Tenant::factory()->create();
    $first->run(function (): void {
        $actor = profileEditor();
        $permissionIds = Permission::pluck('uuid', 'id')->all();
        app(ShopProfilePermissionSeeder::class)->run();
        expect(Permission::pluck('uuid', 'id')->all())->toBe($permissionIds)
            ->and(App\Models\Central\Permissions\Permission::where('name', 'like', 'shop.%')->exists())->toBeFalse();
        $shop = Shop::query()->sole();
        $catalog = app(ShopProfileCatalog::class);
        $before = $catalog->publicProfile();
        expect($before['description'])->toBe($shop->description);
        $payload = profilePayload($shop);
        $payload['description'] = 'Description publique A';
        $payload['contact_phone'] = '0550000000';
        app(ShopProfileService::class)->update($actor, $payload, null, null);
        expect(Activity::where('event', 'shop_profile_updated')->count())->toBe(1)
            ->and(App\Models\Central\Audit\Activity::where('event', 'shop_profile_updated')->count())->toBe(0);
        expect(Shop::query()->sole()->description)->toBe('Description publique A')
            ->and(Shop::query()->sole()->shop_name)->toBe($shop->shop_name)
            ->and($catalog->publicProfile()['description'])->toBe('Description publique A');
        $committedShop = Shop::sole();
        $rollbackData = profilePayload($committedShop);
        $rollbackData['description'] = 'Must roll back';
        expect(fn () => $committedShop->getConnection()->transaction(function () use ($actor, $rollbackData): void {
            app(ShopProfileService::class)->update($actor, $rollbackData, null, null);
            throw new RuntimeException('Rollback probe');
        }))->toThrow(RuntimeException::class, 'Rollback probe');
        expect(Shop::sole()->description)->toBe('Description publique A')
            ->and($catalog->publicProfile()['description'])->toBe('Description publique A')
            ->and(Activity::where('event', 'shop_profile_updated')->count())->toBe(1);
        expect(fn () => app(ShopProfileService::class)->update($actor, $payload, null, null))
            ->toThrow(ValidationException::class); // old form state
    });
    $second->run(function (): void {
        $profile = app(ShopProfileCatalog::class)->publicProfile();
        expect($profile['description'])->not->toBe('Description publique A');
    });
});

test('shop profile update rejects a user without local permission', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        $actor = User::factory()->create([
            'status' => StatusEnum::ACTIVE, 'membership_status' => MembershipStatusEnum::ACTIVE,
            'joined_at' => now(), 'email_verified_at' => now(),
        ]);
        $shop = Shop::query()->sole();
        $data = profilePayload($shop);
        $data['about'] = 'Unauthorized';
        expect(fn () => app(ShopProfileService::class)->update($actor, $data, null, null))
            ->toThrow(AuthorizationException::class);
        expect($shop->fresh()->about)->not->toBe('Unauthorized');
    });
});

test('checkout account requirement is saved per shop and defaults to guest checkout', function (): void {
    $first = Tenant::factory()->create();
    $second = Tenant::factory()->create();

    $first->run(function (): void {
        $actor = profileEditor();
        $shop = Shop::query()->sole();
        $service = app(ShopProfileService::class);

        expect($shop->checkout_requires_account)->toBeFalse();

        $payload = profilePayload($shop);
        $payload['checkout_requires_account'] = true;
        $service->update($actor, $payload, null, null);

        expect(Shop::query()->sole()->checkout_requires_account)->toBeTrue();

        $shop = Shop::query()->sole();
        $payload = profilePayload($shop);
        $payload['checkout_requires_account'] = false;
        $service->update($actor, $payload, null, null);

        expect(Shop::query()->sole()->checkout_requires_account)->toBeFalse();
    });

    $second->run(function (): void {
        expect(Shop::query()->sole()->checkout_requires_account)->toBeFalse();
    });
});

test('branding stores only accepted image bytes under tenant-local storage and media relation', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function () use ($tenant): void {
        Storage::fake('local');
        $actor = profileEditor();
        $actor->givePermissionTo(Permission::findByName('shop.branding.update', 'tenant'));
        $shop = Shop::query()->sole();
        $file = UploadedFile::fake()->image('brand.png', 100, 100);
        app(ShopProfileService::class)->update($actor, profilePayload($shop), $file, null);
        $media = Media::query()->findOrFail(Shop::query()->sole()->logo_media_id);
        expect($media->model_type)->toBe($shop->getMorphClass())
            ->and($media->collection_name)->toBe('shop-logo')
            ->and($media->disk)->toBe('local')
            ->and($media->storage_key)->toContain($tenant->uuid);
        Storage::disk('local')->assertExists($media->storage_key);
    });
});

test('replacing branding persists both media and refreshes public profile urls', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        Storage::fake('local');
        $actor = profileEditor();
        $actor->givePermissionTo(Permission::findByName('shop.branding.update', 'tenant'));
        $service = app(ShopProfileService::class);
        $catalog = app(ShopProfileCatalog::class);
        $shop = Shop::sole();
        $service->update($actor, ['expected_state' => $service->token($shop)],
            UploadedFile::fake()->image('logo.png'), UploadedFile::fake()->image('favicon.png'), brandingOnly: true);
        $first = $catalog->publicProfile();
        $shop = Shop::sole();
        $service->update($actor, ['expected_state' => $service->token($shop)],
            UploadedFile::fake()->image('replacement.png'), null, brandingOnly: true);
        $current = Shop::with(['logoMedia', 'faviconMedia'])->sole();
        $public = $catalog->publicProfile();

        expect($public['logo_url'])->not->toBe($first['logo_url'])
            ->and($public['logo_url'])->toContain($current->logoMedia->uuid)
            ->and($public['favicon_url'])->toBe($first['favicon_url'])
            ->and($public['favicon_url'])->toContain($current->faviconMedia->uuid);
        Storage::disk('local')->assertExists($current->logoMedia->storage_key);
        Storage::disk('local')->assertExists($current->faviconMedia->storage_key);
    });
});

test('failed branding update rolls back the media and its file', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function () use ($tenant): void {
        Storage::fake('local');
        $actor = profileEditor();
        $actor->givePermissionTo(Permission::findByName('shop.branding.update', 'tenant'));
        $shop = Shop::sole();
        $service = app(ShopProfileService::class);
        $before = $shop->only(['logo_media_id', 'favicon_media_id']);

        expect(fn () => $service->update($actor, ['expected_state' => $service->token($shop)],
            UploadedFile::fake()->image('logo.png'), UploadedFile::fake()->create('invalid.txt', 1, 'text/plain'), brandingOnly: true))
            ->toThrow(ValidationException::class);
        expect(Shop::sole()->only(array_keys($before)))->toBe($before)
            ->and(Storage::disk('local')->allFiles('shops/'.$tenant->uuid.'/branding'))->toBe([]);
    });
});

test('profile without obsolete appearance fields preserves stored settings and branding', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        $actor = profileEditor();
        $shop = Shop::sole();
        $shop->forceFill(['theme_code' => 'legacy', 'colors' => ['primary' => '#ABCDEF', 'secondary' => '#112233']])->save();
        $before = $shop->only(['theme_code', 'colors', 'logo_media_id', 'favicon_media_id']);
        $payload = profilePayload($shop);
        unset($payload['theme_code'], $payload['colors']);
        $payload['description'] = 'New description only';
        app(ShopProfileService::class)->update($actor, $payload, null, null);
        expect(Shop::sole()->only(array_keys($before)))->toBe($before)
            ->and(Shop::sole()->description)->toBe('New description only');
    });
});

test('identity update requires branding permission and preserves all other profile fields', function (): void {
    $tenant = Tenant::factory()->create();
    $tenant->run(function (): void {
        Storage::fake('local');
        $actor = profileEditor();
        $shop = Shop::sole();
        $service = app(ShopProfileService::class);
        $payload = ['expected_state' => $service->token($shop), 'description' => 'Not an identity field'];
        expect(fn () => $service->update($actor, $payload, UploadedFile::fake()->image('denied.png'), null, brandingOnly: true))
            ->toThrow(AuthorizationException::class);
        $actor->givePermissionTo(Permission::findByName('shop.branding.update', 'tenant'));
        $before = $shop->only(['description', 'theme_code', 'colors', 'cart_lifetime_days', 'favicon_media_id']);
        $service->update($actor, $payload, UploadedFile::fake()->image('brand.png'), null, brandingOnly: true);
        $after = Shop::sole();
        expect($after->only(array_keys($before)))->toBe($before)
            ->and($after->logo_media_id)->not->toBeNull();
        expect(fn () => $service->update($actor, $payload, UploadedFile::fake()->image('stale.png'), null, brandingOnly: true))
            ->toThrow(ValidationException::class);
    });
});

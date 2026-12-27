<?php

use App\Http\Controllers\Storefront\ShopBrandingController;
use App\Http\Controllers\Tenant\Admin\Catalog\CategoryController;
use App\Http\Controllers\Tenant\Admin\Catalog\TagController;
use App\Http\Controllers\Tenant\Admin\Dashboard\DashboardController;
use App\Http\Controllers\Tenant\Admin\Products\ProductController;
use App\Http\Controllers\Tenant\Admin\Stock\StockController;
use App\Http\Controllers\Tenant\Admin\Products\ProductPromotionController;
use App\Http\Controllers\Tenant\Admin\Products\ProductReviewModerationController;
use App\Http\Controllers\Tenant\Admin\Products\ProductImageController;
use App\Http\Controllers\Tenant\Admin\Products\ProductOptionController;
use App\Http\Controllers\Tenant\Admin\Products\ProductPublicationController;
use App\Http\Controllers\Tenant\Admin\Products\ProductVariantController;
use App\Http\Controllers\Tenant\Auth\AcceptTeamInvitationController;
use App\Http\Controllers\Tenant\Auth\LoginController;
use App\Http\Controllers\Tenant\Auth\OwnerLoginController;
use App\Http\Controllers\Tenant\Auth\PasskeyController;
use App\Http\Controllers\Tenant\Auth\PasswordResetController;
use App\Http\Controllers\Tenant\Auth\TwoFactorChallengeController;
use App\Http\Controllers\Tenant\Diagnostics\DatabaseDiagnosticsController;
use App\Http\Controllers\Tenant\Settings\AccountSettingsController;
use App\Http\Controllers\Tenant\Settings\EmailSettingsController;
use App\Http\Controllers\Tenant\Settings\ProfilePhotoController;
use App\Http\Controllers\Tenant\Settings\TwoFactorSettingsController;
use App\Http\Middleware\EnsureLocalDiagnostics;
use App\Http\Middleware\Tenant\EnsureActiveTenantAccount;
use App\Http\Middleware\Tenant\EnsureTenantAvailable;
use App\Http\Middleware\Tenant\FinishTenantRequest;
use Illuminate\Support\Facades\Route;
use Stancl\Tenancy\Middleware\InitializeTenancyByDomain;
use Stancl\Tenancy\Middleware\PreventAccessFromCentralDomains;

Route::middleware([
    FinishTenantRequest::class,
    PreventAccessFromCentralDomains::class,
    EnsureTenantAvailable::class,
    InitializeTenancyByDomain::class,
    'web',
])->name('tenant.')->group(function (): void {
    require __DIR__.'/storefront.php';
    Route::get('login', [OwnerLoginController::class, 'show'])->name('login');
    Route::post('login', LoginController::class)->middleware('throttle:6,1')->name('login.store');
    Route::get('two-factor-challenge', [TwoFactorChallengeController::class, 'show'])->name('two-factor.challenge');
    Route::post('two-factor-challenge', [TwoFactorChallengeController::class, 'verify'])->middleware('throttle:6,1')->name('two-factor.verify');
    Route::get('passkeys/login/options', [PasskeyController::class, 'loginOptions'])->name('passkeys.login.options');
    Route::post('passkeys/login', [PasskeyController::class, 'login'])->middleware('throttle:6,1')->name('passkeys.login');
    Route::get('forgot-password', [PasswordResetController::class, 'forgot'])->name('password.request');
    Route::post('forgot-password', [PasswordResetController::class, 'email'])->middleware('throttle:3,1')->name('password.email');
    Route::get('reset-password/{token}', [PasswordResetController::class, 'reset'])->name('password.reset');
    Route::post('reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:6,1')->name('password.update');
    Route::get('invitations/{invitation}/accept', [AcceptTeamInvitationController::class, 'show'])
        ->whereUuid('invitation')->name('invitations.show');
    Route::post('invitations/{invitation}/accept', [AcceptTeamInvitationController::class, 'accept'])
        ->whereUuid('invitation')->middleware('throttle:6,1')->name('invitations.accept');
    Route::post('invitations/{invitation}/changer-de-compte', [AcceptTeamInvitationController::class, 'switchAccount'])
        ->whereUuid('invitation')->middleware('auth:tenant')->name('invitations.switch-account');
    Route::get('auth/owner/start', [OwnerLoginController::class, 'start'])
        ->middleware('signed:relative')->block(10, 10)->name('owner-login.start');
    Route::get('auth/owner', [OwnerLoginController::class, 'accept'])
        ->middleware('signed:relative')->block(10, 10)->name('owner-login');
    Route::post('logout', [OwnerLoginController::class, 'logout'])
        ->middleware('auth:tenant')->name('logout');
    Route::get('admin', DashboardController::class)
        ->middleware(['auth:tenant', EnsureActiveTenantAccount::class])->name('dashboard');

    // Public images only: the controller verifies the image belongs to this shop.
    Route::get('/branding/{kind}', ShopBrandingController::class)
        ->whereIn('kind', ['logo', 'favicon'])->name('shop-profile.branding');

    // All administration routes in this file require auth:tenant and fresh Policies.
    require __DIR__.'/tenant/admin/shop-profile.php';
        require __DIR__.'/tenant/admin/content-pages.php';

    Route::middleware(['auth:tenant', EnsureActiveTenantAccount::class])->group(function (): void {
        Route::controller(\App\Http\Controllers\Tenant\Admin\Orders\OrderController::class)
            ->prefix('admin/orders')->name('admin.orders.')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::get('{order}', 'show')->whereUuid('order')->name('show');
                Route::post('{order}/cancel', 'cancel')->whereUuid('order')->name('cancel');
                Route::post('{order}/confirm', 'confirm')->whereUuid('order')->name('confirm');
            });
        Route::controller(\App\Http\Controllers\Tenant\Admin\Shipping\CustomerShippingRateController::class)
            ->prefix('admin/delivery-rates')->name('admin.shipping.rates.')->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
            });
        Route::controller(StockController::class)->prefix('admin/stock')->name('admin.stock.')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('{variant}', 'show')->whereUuid('variant')->name('show');
            Route::post('{variant}/movements', 'store')->whereUuid('variant')->name('store');
            Route::post('{variant}/transformations', 'transform')->whereUuid('variant')->name('transform');
        });
        Route::get('admin/products/{product}/reviews', [ProductReviewModerationController::class, 'index'])->whereUuid('product')->name('admin.products.reviews');
        Route::patch('admin/products/{product}/reviews/{review}', [ProductReviewModerationController::class, 'update'])->whereUuid(['product', 'review'])->name('admin.products.reviews.update');
        Route::get('admin/products/{product}/promotions', [ProductPromotionController::class, 'index'])->whereUuid('product')->name('admin.products.promotions');
        Route::post('admin/products/{product}/promotions', [ProductPromotionController::class, 'store'])->whereUuid('product')->name('admin.products.promotions.store');
        Route::patch('admin/products/{product}/promotions/{promotion}', [ProductPromotionController::class, 'toggle'])->whereUuid(['product', 'promotion'])->name('admin.products.promotions.toggle');
        require __DIR__.'/tenant/admin/storefront.php';
        Route::patch('admin/products/{product}/publication', ProductPublicationController::class)->whereUuid('product')->name('admin.products.publication');
        Route::get('admin/products/{product}/images', [ProductImageController::class, 'index'])->whereUuid('product')->name('admin.products.images');
        Route::post('admin/products/{product}/images', [ProductImageController::class, 'store'])->whereUuid('product')->name('admin.products.images.store');
        Route::get('admin/products/{product}/images/{media}', [ProductImageController::class, 'show'])->whereUuid(['product', 'media'])->name('admin.products.images.show');
        Route::get('admin/products/{product}/variants', [ProductVariantController::class, 'edit'])->whereUuid('product')->name('admin.products.variants');
        Route::put('admin/products/{product}/variants/{variant}', [ProductVariantController::class, 'update'])->whereUuid(['product', 'variant'])->name('admin.products.variants.update');
        Route::get('admin/products/{product}/options', [ProductOptionController::class, 'edit'])->whereUuid('product')->name('admin.products.options');
        Route::post('admin/products/{product}/options', [ProductOptionController::class, 'store'])->whereUuid('product')->name('admin.products.options.store');
        Route::put('admin/products/{product}/options', [ProductOptionController::class, 'update'])->whereUuid('product')->name('admin.products.options.update');
        Route::controller(ProductController::class)->prefix('admin/products')->name('admin.products.')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('{product}/edit', 'edit')->whereUuid('product')->name('edit');
            Route::put('{product}', 'update')->whereUuid('product')->name('update');
        });
        Route::controller(CategoryController::class)->prefix('admin/categories')->name('admin.categories.')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('{category}/edit', 'edit')->whereUuid('category')->name('edit');
            Route::put('{category}', 'update')->whereUuid('category')->name('update');
        });
        Route::controller(TagController::class)->prefix('admin/tags')->name('admin.tags.')->group(function (): void {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('{tag}/edit', 'edit')->whereUuid('tag')->name('edit');
            Route::put('{tag}', 'update')->whereUuid('tag')->name('update');
        });
        Route::get('settings', [AccountSettingsController::class, 'show'])->name('settings.show');
        Route::put('settings/profile', [AccountSettingsController::class, 'updateProfile'])->name('settings.profile');
        Route::put('settings/password', [AccountSettingsController::class, 'updatePassword'])->name('settings.password');
        Route::delete('settings/account', [AccountSettingsController::class, 'destroy'])->name('settings.destroy');
        Route::get('profile-photos/{user}', [ProfilePhotoController::class, 'show'])->whereUuid('user')->middleware('signed:relative')->name('profile-photo.show');
        Route::post('settings/photo', [ProfilePhotoController::class, 'update'])->name('profile-photo.update');
        Route::delete('settings/photo', [ProfilePhotoController::class, 'destroy'])->name('profile-photo.destroy');
        Route::post('settings/two-factor', [TwoFactorSettingsController::class, 'enable'])->name('settings.two-factor.enable');
        Route::post('settings/two-factor/confirm', [TwoFactorSettingsController::class, 'confirm'])->name('settings.two-factor.confirm');
        Route::post('settings/two-factor/recovery', [TwoFactorSettingsController::class, 'recovery'])->name('settings.two-factor.recovery');
        Route::delete('settings/two-factor', [TwoFactorSettingsController::class, 'disable'])->name('settings.two-factor.disable');
        Route::post('settings/email', [EmailSettingsController::class, 'requestChange'])->name('settings.email.request');
        Route::get('settings/email/confirm', [EmailSettingsController::class, 'confirm'])->middleware('signed:relative')->name('settings.email.confirm');
        Route::post('settings/passkeys/prepare', [PasskeyController::class, 'prepare'])->name('passkeys.prepare');
        Route::get('settings/passkeys/options', [PasskeyController::class, 'registrationOptions'])->name('passkeys.options');
        Route::post('settings/passkeys', [PasskeyController::class, 'register'])->name('passkeys.register');
        Route::delete('settings/passkeys/{uuid}', [PasskeyController::class, 'destroy'])->whereUuid('uuid')->name('passkeys.destroy');
        require __DIR__.'/tenant/admin/roles.php';
        require __DIR__.'/tenant/admin/permissions.php';
        require __DIR__.'/tenant/admin/team.php';
    });

    Route::get('/_dev/database', DatabaseDiagnosticsController::class)
        ->middleware(EnsureLocalDiagnostics::class)->name('database-diagnostics');
});

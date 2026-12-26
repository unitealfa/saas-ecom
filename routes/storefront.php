<?php

use App\Http\Controllers\Storefront\AppearanceImageController;
use App\Http\Controllers\Storefront\LandingPageController;
use App\Http\Controllers\Storefront\ProductImageController;
use App\Http\Controllers\Storefront\ProductReviewController;
use App\Http\Controllers\Storefront\StorefrontController;
use Illuminate\Support\Facades\Route;

require __DIR__.'/storefront-cart.php';

Route::controller(\App\Http\Controllers\Storefront\CustomerAccountController::class)
    ->prefix('compte')->name('storefront.customer.')->group(function (): void {
        Route::get('/connexion', 'show')->name('login');
        Route::post('/connexion', 'requestCode')->middleware('throttle:3,1')->name('code.request');
        Route::get('/verification', 'showCode')->name('verify');
        Route::post('/verification', 'verify')->middleware('throttle:6,1')->name('verify.store');
        Route::get('/', 'profile')->name('profile');
        Route::get('/commandes', 'orders')->name('orders');
        Route::put('/', 'update')->name('update');
        Route::post('/deconnexion', 'logout')->name('logout');
    });

Route::get('/', StorefrontController::class)->name('home');
Route::get('/categories/{slug}', [StorefrontController::class, 'category'])->name('storefront.category');
Route::get('/conditions-de-vente', [LandingPageController::class, 'salesTerms'])->name('storefront.sales-terms');
Route::get('/_aydra/landing-media/{page}/{media}', [LandingPageController::class, 'image'])
    ->whereUuid(['page', 'media'])->name('storefront.landing.image');
Route::get('/pages/{slug}', [LandingPageController::class, 'show'])->where('slug', '[a-z0-9]+(?:-[a-z0-9]+)*')->name('storefront.landing');
Route::get('/produits/{product}', [StorefrontController::class, 'product'])->whereUuid('product')->name('storefront.product');
Route::get('/produits/{product}/prix', [StorefrontController::class, 'productQuote'])->whereUuid('product')->middleware('throttle:60,1')->name('storefront.product.quote');
Route::get('/produits/{product}/avis', [ProductReviewController::class, 'index'])->whereUuid('product')->name('storefront.reviews');
Route::post('/produits/{product}/avis', [ProductReviewController::class, 'store'])->whereUuid('product')->middleware('throttle:6,1')->name('storefront.reviews.store');
Route::get('/vitrine/images/{page}/{media}', AppearanceImageController::class)
    ->whereUuid(['page', 'media'])->name('storefront.appearance-image');
Route::get('/vitrine/produits/images/{media}', ProductImageController::class)
    ->whereUuid('media')->name('storefront.product-image');

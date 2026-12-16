<?php

use App\Http\Controllers\Storefront\AppearanceImageController;
use App\Http\Controllers\Storefront\ProductImageController;
use App\Http\Controllers\Storefront\ProductReviewController;
use App\Http\Controllers\Storefront\StorefrontController;
use Illuminate\Support\Facades\Route;

Route::get('/', StorefrontController::class)->name('home');
Route::get('/categories/{slug}', [StorefrontController::class, 'category'])->name('storefront.category');
Route::get('/produits/{product}', [StorefrontController::class, 'product'])->whereUuid('product')->name('storefront.product');
Route::get('/produits/{product}/prix', [StorefrontController::class, 'productQuote'])->whereUuid('product')->middleware('throttle:60,1')->name('storefront.product.quote');
Route::get('/produits/{product}/avis', [ProductReviewController::class, 'index'])->whereUuid('product')->name('storefront.reviews');
Route::post('/produits/{product}/avis', [ProductReviewController::class, 'store'])->whereUuid('product')->middleware('throttle:6,1')->name('storefront.reviews.store');
Route::get('/vitrine/images/{page}/{media}', AppearanceImageController::class)
    ->whereUuid(['page', 'media'])->name('storefront.appearance-image');
Route::get('/vitrine/produits/images/{media}', ProductImageController::class)
    ->whereUuid('media')->name('storefront.product-image');

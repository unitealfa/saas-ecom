<?php

use App\Http\Controllers\Storefront\AppearanceImageController;
use App\Http\Controllers\Storefront\ProductImageController;
use App\Http\Controllers\Storefront\StorefrontController;
use Illuminate\Support\Facades\Route;

Route::get('/', StorefrontController::class)->name('home');
Route::get('/categories/{slug}', [StorefrontController::class, 'category'])->name('storefront.category');
Route::get('/vitrine/images/{page}/{media}', AppearanceImageController::class)
    ->whereUuid(['page', 'media'])->name('storefront.appearance-image');
Route::get('/vitrine/produits/images/{media}', ProductImageController::class)
    ->whereUuid('media')->name('storefront.product-image');

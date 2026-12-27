<?php

use App\Http\Controllers\Storefront\GuestCartController;
use Illuminate\Support\Facades\Route;

Route::get('/panier', [GuestCartController::class, 'show'])->name('storefront.cart');
Route::post('/panier/produits/{product}', [GuestCartController::class, 'add'])
    ->whereUuid('product')->middleware('throttle:60,1')->name('storefront.cart.add');
Route::patch('/panier/articles/{line}', [GuestCartController::class, 'update'])
    ->whereUuid('line')->middleware('throttle:60,1')->name('storefront.cart.update');
Route::delete('/panier/articles/{line}', [GuestCartController::class, 'remove'])
    ->whereUuid('line')->middleware('throttle:60,1')->name('storefront.cart.remove');

Route::get('/commande/preparer', [\App\Http\Controllers\Storefront\CheckoutPreparationController::class, 'show'])
    ->middleware([\App\Http\Middleware\Tenant\EnsureStorefrontCustomer::class, 'throttle:60,1'])->name('storefront.checkout.prepare');
Route::post('/commande/preparer', [\App\Http\Controllers\Storefront\CheckoutPreparationController::class, 'review'])
    ->middleware([\App\Http\Middleware\Tenant\EnsureStorefrontCustomer::class, 'throttle:20,1'])->name('storefront.checkout.review');
Route::post('/commande', [\App\Http\Controllers\Storefront\CheckoutPreparationController::class, 'submit'])
    ->middleware([\App\Http\Middleware\Tenant\EnsureStorefrontCustomer::class, 'throttle:20,1'])->name('storefront.checkout.submit');

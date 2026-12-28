<?php

use App\Http\Controllers\Tenant\Admin\Orders\OrderController;
use Illuminate\Support\Facades\Route;

// Loaded inside the initialized tenant and authenticated administration group.
Route::controller(OrderController::class)->prefix('admin/orders')->name('admin.orders.')->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::get('{order}', 'show')->whereUuid('order')->name('show');
    Route::post('{order}/cancel', 'cancel')->whereUuid('order')->name('cancel');
    Route::post('{order}/delivery', 'defineDelivery')->whereUuid('order')->name('delivery');
    Route::post('{order}/confirm', 'confirm')->whereUuid('order')->name('confirm');
    Route::post('{order}/items/{item}/variant', 'changeVariant')->whereUuid('order')->whereUuid('item')->name('items.variant');
});

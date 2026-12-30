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
    Route::post('{order}/delivery/assign', 'assignPrivateCourier')->whereUuid('order')->name('delivery.assign');
    Route::post('{order}/delivery/action', 'merchantShipmentAction')->whereUuid('order')->name('delivery.action');
    Route::post('{order}/items/{item}/variant', 'changeVariant')->whereUuid('order')->whereUuid('item')->name('items.variant');
    Route::post('{order}/items/{item}/product', 'replaceProduct')->whereUuid('order')->whereUuid('item')->name('items.product');
    Route::post('{order}/items/{item}/quantity', 'changeQuantity')->whereUuid('order')->whereUuid('item')->name('items.quantity');
    Route::post('{order}/items/{item}/price', 'changePrice')->whereUuid('order')->whereUuid('item')->name('items.price');
});

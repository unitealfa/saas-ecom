<?php

use App\Http\Controllers\Tenant\Admin\Shipping\PrivateCourierController;
use App\Http\Controllers\Tenant\CourierWorkspaceController;
use App\Http\Middleware\Tenant\EnsureActiveTenantAccount;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:tenant', EnsureActiveTenantAccount::class])
    ->prefix('admin/delivery/couriers')->name('admin.shipping.couriers.')->controller(PrivateCourierController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::patch('{courier}', 'update')->whereUuid('courier')->name('update');
    });

Route::middleware(['auth:tenant', EnsureActiveTenantAccount::class])
    ->prefix('livreur')->name('courier.')->controller(CourierWorkspaceController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('{shipment}', 'show')->whereUuid('shipment')->name('shipments.show');
        Route::post('{shipment}/transition', 'transition')->whereUuid('shipment')->name('shipments.transition');
    });

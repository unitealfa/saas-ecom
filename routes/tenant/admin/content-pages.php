<?php

use App\Http\Controllers\Tenant\Admin\Storefront\LandingPageController;
use Illuminate\Support\Facades\Route;

Route::controller(LandingPageController::class)->prefix('admin/content-pages')->name('admin.content-pages.')->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::middleware(['auth:tenant', \App\Http\Middleware\Tenant\EnsureActiveTenantAccount::class])->group(function (): void {
        Route::get('sales-terms', 'salesTerms')->name('sales-terms');
        Route::put('sales-terms', 'saveSalesTerms')->name('sales-terms.update');
        Route::patch('sales-terms/publication', 'publishSalesTerms')->name('sales-terms.publication');
    });
    Route::get('create', 'create')->name('create');
    Route::post('/', 'store')->name('store');
    Route::post('{page}/preview', 'livePreview')->whereUuid('page')->middleware('throttle:60,1')->name('preview.live');
    Route::get('{page}/preview', 'preview')->whereUuid('page')->name('preview');
    Route::get('{page}/edit', 'edit')->whereUuid('page')->name('edit');
    Route::put('{page}', 'update')->whereUuid('page')->name('update');
    Route::patch('{page}/publication', 'publication')->whereUuid('page')->name('publication');
    Route::delete('{page}', 'archive')->whereUuid('page')->name('archive');
    Route::post('{page}/restore', 'restore')->whereUuid('page')->name('restore');
    Route::post('{page}/urls', 'addUrl')->whereUuid('page')->name('urls.store');
    Route::delete('{page}/urls/{url}', 'removeUrl')->whereUuid(['page', 'url'])->name('urls.destroy');
    Route::post('{page}/images', 'addImage')->whereUuid('page')->name('images.store');
    Route::delete('{page}/images', 'removeImages')->whereUuid('page')->name('images.bulk-destroy');
    Route::delete('{page}/images/{media}', 'removeImage')->whereUuid(['page', 'media'])->name('images.destroy');
});

<?php

use App\Http\Controllers\Tenant\Admin\Shop\ShopProfileController;
use App\Http\Controllers\Tenant\Admin\Storefront\AppearanceController;
use Illuminate\Support\Facades\Route;

Route::get('admin/apparence/identite-visuelle', [ShopProfileController::class, 'identity'])->name('admin.storefront.identity');
Route::put('admin/apparence/identite-visuelle', [ShopProfileController::class, 'updateIdentity'])->name('admin.storefront.identity.update');

Route::controller(AppearanceController::class)->prefix('admin/apparence')->name('admin.storefront.')->group(function (): void {
    Route::get('/', 'index')->name('index');
    Route::get('/templates', 'templates')->name('templates');
    Route::get('/categories', 'categories')->name('categories');
    Route::get('/en-tete', 'header')->name('header');
    Route::get('/pied-de-page', 'footer')->name('footer');
    Route::get('/apercu', 'preview')->name('preview');
    Route::get('/apercu/images/{page}/{media}', 'previewImage')->whereUuid(['page', 'media'])->name('preview-image');
    Route::post('/initialiser', 'initialize')->name('initialize');
    Route::put('/templates', 'updateTemplates')->name('templates.update');
    Route::put('/en-tete', 'updateHeader')->name('header.update');
    Route::put('/pied-de-page', 'updateFooter')->name('footer.update');
    Route::put('/contenu', 'updateContent')->name('content.update');
    Route::post('/preparer-images', 'prepareMediaPage')->name('images.prepare');
    Route::put('/categorie-template', 'updateCategoryTemplate')->name('category-template.update');
    Route::post('/images/{page}', 'addImage')->whereUuid('page')->name('images.add');
    Route::put('/images/{page}/{media}', 'replaceImage')->whereUuid(['page', 'media'])->name('images.replace');
    Route::delete('/images/{page}/{media}', 'removeImage')->whereUuid(['page', 'media'])->name('images.remove');
    Route::put('/images/{page}', 'reorderImages')->whereUuid('page')->name('images.reorder');
    Route::post('/publier', 'publish')->name('publish');
    Route::post('/abandonner', 'discard')->name('discard');
    Route::post('/reinitialiser', 'reset')->name('reset');
});

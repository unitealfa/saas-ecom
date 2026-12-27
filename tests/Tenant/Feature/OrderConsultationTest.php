<?php

use App\Services\Tenant\Orders\OrderLabels;
use App\Services\Tenant\Orders\OrderReadAccess;
use Illuminate\Support\Facades\Route;

test('order consultation has protected tenant routes', function (): void {
    expect(Route::has('tenant.admin.orders.index'))->toBeTrue()
        ->and(Route::has('tenant.admin.orders.show'))->toBeTrue()
        ->and(Route::getRoutes()->getByName('tenant.admin.orders.index')->gatherMiddleware())->toContain('auth:tenant')
        ->and(OrderReadAccess::allows(null))->toBeFalse();
});

test('order labels preserve documented codes', function (): void {
    expect(OrderLabels::label(OrderLabels::STATUSES, 1))->toBe('En attente de confirmation')
        ->and(OrderLabels::label(OrderLabels::STATUSES, 5))->toBe('Brouillon')
        ->and(OrderLabels::label(OrderLabels::STATUSES, 99))->toBe('Code inconnu (99)')
        ->and(OrderLabels::label(OrderLabels::DELIVERY, null))->toBe('Non renseigné');
});

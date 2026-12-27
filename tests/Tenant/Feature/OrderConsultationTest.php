<?php

use App\Models\Tenant\Orders\Order;
use App\Policies\Tenant\OrderPolicy;
use App\Services\Tenant\Orders\OrderLabels;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

test('order consultation has protected tenant routes', function (): void {
    $routes = collect(Route::getRoutes());

    expect(Route::has('tenant.admin.orders.index'))->toBeTrue()
        ->and(Route::has('tenant.admin.orders.show'))->toBeTrue()
        ->and(Gate::getPolicyFor(Order::class))->toBeInstanceOf(OrderPolicy::class);

    foreach (['index', 'show', 'cancel', 'confirm'] as $action) {
        $name = 'tenant.admin.orders.'.$action;
        expect($routes->filter(fn ($route): bool => $route->getName() === $name))->toHaveCount(1)
            ->and(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain('auth:tenant');
    }
});

test('order labels preserve documented codes', function (): void {
    expect(OrderLabels::label(OrderLabels::STATUSES, 1))->toBe('En attente de confirmation')
        ->and(OrderLabels::label(OrderLabels::STATUSES, 5))->toBe('Brouillon')
        ->and(OrderLabels::label(OrderLabels::STATUSES, 99))->toBe('Code inconnu (99)')
        ->and(OrderLabels::label(OrderLabels::DELIVERY, null))->toBe('Non renseigné');
});

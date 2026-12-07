<?php

use App\Enums\Central\Billing\DocumentTypeEnum;
use App\Enums\Central\Billing\TriggerEventEnum;
use App\Enums\Central\Geography\GeoZoneTypeEnum;
use App\Enums\Central\Subscriptions\PaymentChoiceEnum;
use App\Enums\Central\Users\StatusEnum;
use App\Models\Central\Audit\Activity;
use App\Models\Central\Countries\Country;
use App\Models\Central\Deployments\TenantSchemaDeployment;
use App\Models\Central\Features\Feature;
use App\Models\Central\Media\Media;
use App\Models\Central\Permissions\Permission;
use App\Models\Central\Roles\Role;
use App\Models\Central\Shipping\CarrierGeoMapping;
use App\Models\Central\Shipping\PickupPoint;
use App\Models\Central\Shipping\ShippingCarrier;
use App\Models\Central\Subscriptions\SubscriptionRequest;
use App\Models\Central\Tenants\Tenant;
use App\Models\User;
use App\Services\Central\Billing\BillingRuleService;
use App\Services\Central\Billing\OwnerPaymentCorrectionService;
use App\Services\Central\Billing\SaasCreditNoteService;
use App\Services\Central\Billing\SaasPaymentService;
use Database\Factories\Central\DomainFactory;
use Database\Seeders\Central\AuthorizationSeeder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Stancl\Tenancy\Events\TenantCreated;

require_once dirname(__DIR__, 3).'/Support/ManualBillingFixtures.php';

test('central administrators without permissions receive 403 on administrative endpoints', function (string $method, string $routeName): void {
    $actor = User::factory()->create();
    $merchant = User::factory()->create(['status' => StatusEnum::PENDING]);
    $staff = User::factory()->create();
    Permission::findOrCreate('saas.users.view', 'central');
    $role = Role::createWithPermissions('audit-staff', ['saas.users.view' => 9999]);
    $staff->assignRole($role);
    Event::fake([TenantCreated::class]);
    $tenant = Tenant::factory()->create(['user_id' => $merchant->id]);
    $parameters = [
        'user' => str_starts_with($routeName, 'central.staff.') ? $staff : $merchant,
        'role' => $role,
        'country' => Country::findOrFail($actor->country_id),
        'tenant' => $tenant,
    ];
    $route = app('router')->getRoutes()->getByName($routeName);
    expect($route)->not->toBeNull();
    $parameters = array_intersect_key($parameters, array_flip($route->parameterNames()));

    $this->actingAs($actor, 'central')->json($method, route($routeName, $parameters))->assertForbidden();

    expect($merchant->fresh()->status)->toBe(StatusEnum::PENDING);
    expect($staff->fresh()->trashed())->toBeFalse();
    Event::assertDispatchedTimes(TenantCreated::class, 1);
})->with([
    ['GET', 'central.users.index'], ['GET', 'central.users.create'], ['POST', 'central.users.store'],
    ['GET', 'central.users.show'], ['GET', 'central.users.edit'], ['PUT', 'central.users.update'],
    ['DELETE', 'central.users.destroy'], ['GET', 'central.users.history'], ['PATCH', 'central.users.status'],
    ['POST', 'central.users.invitation'], ['GET', 'central.users.pending'],
    ['POST', 'central.users.approve'], ['POST', 'central.users.reject'],
    ['POST', 'central.users.legal.validate'], ['POST', 'central.users.legal.reject'],
    ['GET', 'central.staff.index'], ['GET', 'central.staff.create'], ['POST', 'central.staff.store'],
    ['GET', 'central.staff.show'], ['GET', 'central.staff.edit'], ['PUT', 'central.staff.update'],
    ['DELETE', 'central.staff.destroy'], ['PATCH', 'central.staff.status'], ['POST', 'central.staff.invitation'],
    ['GET', 'central.staff.roles.edit'], ['PUT', 'central.staff.roles.update'], ['POST', 'central.staff.roles.renew'],
    ['GET', 'central.staff.permissions.index'], ['PUT', 'central.staff.permissions.update'],
    ['GET', 'central.roles.index'], ['GET', 'central.roles.create'], ['POST', 'central.roles.store'],
    ['GET', 'central.roles.show'], ['GET', 'central.roles.edit'], ['PUT', 'central.roles.update'], ['DELETE', 'central.roles.destroy'],
    ['GET', 'central.permissions.index'],
    ['GET', 'central.countries.index'], ['GET', 'central.countries.create'], ['POST', 'central.countries.store'],
    ['GET', 'central.countries.edit'], ['PUT', 'central.countries.update'],
    ['PATCH', 'central.countries.activate'], ['DELETE', 'central.countries.destroy'],
    ['GET', 'central.tenants.index'], ['GET', 'central.tenants.create'], ['GET', 'central.tenants.show'],
    ['GET', 'central.tenants.edit'], ['PUT', 'central.tenants.update'], ['GET', 'central.tenants.history'],
    ['POST', 'central.tenants.suspend'], ['POST', 'central.tenants.activate'], ['POST', 'central.tenants.archive'],
    ['PUT', 'central.tenants.priorities'], ['GET', 'central.users.tenants.create'], ['POST', 'central.users.tenants.store'],
]);

test('a central account cannot retry another merchants failed provisioning without permission', function (): void {
    $actor = User::factory()->create();
    Event::fake([TenantCreated::class]);
    $tenant = Tenant::factory()->create(['status' => App\Enums\Central\Tenants\StatusEnum::PROVISIONING_FAILED]);

    $this->actingAs($actor, 'central')->postJson(route('owner.shops.retry', $tenant))->assertForbidden();

    expect($tenant->fresh()->status)->toBe(App\Enums\Central\Tenants\StatusEnum::PROVISIONING_FAILED);
    Event::assertDispatchedTimes(TenantCreated::class, 1);
});

test('personnel permission consultation does not require the modification permission', function (): void {
    $this->seed(AuthorizationSeeder::class);
    $role = Role::createWithPermissions('permission-observer', ['saas.staff.permissions.view' => 9999]);
    $actor = User::factory()->create();
    $actor->assignRole($role);
    $target = User::factory()->create();
    $target->assignRole(Role::findByName('user-reader', 'central'));

    $this->actingAs($actor, 'central')->get(route('central.staff.permissions.index', $target))->assertOk();

    expect($actor->can('saas.staff.permissions.update'))->toBeFalse();
});

test('SaaS personnel with a retained profile and no effective permissions receive 403 on every admin route', function (): void {
    Notification::fake();
    Queue::fake();
    $f = manualPaymentFixture();
    // manualPaymentFixture seeds the canonical user-reader role with this composition.
    $role = Role::findByName('user-reader', 'central');
    $actor = User::factory()->create();
    $actor->assignRole($role);
    $actor->revokePermissionTo('saas.users.view');
    $merchant = User::factory()->create(['status' => StatusEnum::PENDING]);
    $staff = User::factory()->create();
    $staff->assignRole($role);
    Event::fake([TenantCreated::class]);
    $tenant = Tenant::factory()->create(['user_id' => $merchant->id]);
    $carrier = ShippingCarrier::factory()->create();
    $point = PickupPoint::factory()->create(['carrier_id' => $carrier->id]);
    $mapping = new CarrierGeoMapping;
    $mapping->forceFill(['carrier_id' => $carrier->id, 'geographic_area_id' => $point->province_id,
        'zone_type' => GeoZoneTypeEnum::PROVINCE, 'external_code' => 'TEST-ADMIN-AREA',
        'external_name' => 'Wilaya de test', 'external_province_code' => 'TEST-ADMIN-AREA',
        'verification_source' => 'test', 'mapping_version' => 1, 'is_active' => false])->save();
    $payment = app(SaasPaymentService::class)->recordCashPayment($f['actor'], $f['invoice'], [
        'amount' => '3000.00', 'currency' => 'DZD', 'occurred_at' => now()->toDateTimeString(),
        'operation_id' => (string) Str::uuid(), 'received' => true,
    ]);
    $rules = app(BillingRuleService::class);
    $rule = $rules->create($f['actor'], ['code' => 'credit.admin.route.test', 'trigger_event' => TriggerEventEnum::INVOICE_CORRECTION->value,
        'parameters' => ['document_type' => DocumentTypeEnum::CREDIT_NOTE->value, 'payment_due_days' => 0]], (string) Str::uuid());
    $rules->validateRule($f['actor'], $rule, $rule->managementState(), 'TEST-CREDIT');
    $rule->refresh();
    $rules->activate($f['actor'], $rule, $rule->managementState(), now()->subDay()->toDateTimeString(), null);
    $credit = app(SaasCreditNoteService::class)->createCreditNoteDraft($f['actor'], $f['invoice'], [
        'billing_rule_uuid' => $rule->uuid, 'operation_id' => (string) Str::uuid(),
        'expected_state' => $f['invoice']->managementState(), 'reason' => 'Correction de test',
        'lines' => [['original_line_uuid' => $f['invoice']->lines()->sole()->uuid, 'quantity' => '0.1',
            'total_amount' => '500.00', 'reason' => 'Correction de test']],
    ]);
    app(OwnerPaymentCorrectionService::class)->report($f['owner'], $payment, (string) Str::uuid(), 'Correction de test');
    $report = Activity::forSubject($payment)->where('event', OwnerPaymentCorrectionService::EVENT)->sole();
    $subscriptionRequest = new SubscriptionRequest;
    $subscriptionRequest->forceFill(['user_id' => $f['owner']->id, 'payment_choice' => PaymentChoiceEnum::CASH,
        'operation_key' => (string) Str::uuid(), 'initial_payload_hash' => hash('sha256', 'admin-route-fixture'),
        'submitted_at' => now()])->save();
    $parameters = ['user' => $merchant, 'role' => $role, 'tenant' => $tenant,
        'country' => Country::findOrFail($actor->country_id), 'carrier' => $carrier,
        'mapping' => $mapping, 'point' => $point, 'area' => $mapping->area,
        'domain' => DomainFactory::new()->create(['tenant_id' => $tenant->id]),
        'deployment' => TenantSchemaDeployment::factory()->create(['tenant_id' => $tenant->id]),
        'feature' => Feature::factory()->create(), 'plan' => $f['subscription']->plan,
        'subscription' => $f['subscription'], 'subscriptionRequest' => $subscriptionRequest,
        'invoice' => $f['invoice'], 'credit' => $credit, 'payment' => $payment,
        'delivery' => $f['invoice']->deliveries()->sole(), 'activity' => $report, 'report' => $report,
        'media' => Media::factory()->create(['model_id' => $f['owner']->id, 'created_by_id' => $f['actor']->id])];
    $routes = collect(app('router')->getRoutes()->getRoutes())->filter(fn ($route): bool => $route->getDomain() === parse_url(config('app.url'), PHP_URL_HOST)
        && str_starts_with($route->uri(), 'admin/'));
    expect($actor->hasRole($role))->toBeTrue();
    expect($actor->getAllPermissions())->toBeEmpty();
    expect($routes)->not->toBeEmpty();
    $this->actingAs($actor, 'central');

    foreach ($routes as $route) {
        $arguments = [...$parameters, 'user' => str_starts_with($route->getName(), 'central.staff.') ? $staff : $merchant];
        $arguments = array_intersect_key($arguments, array_flip($route->parameterNames()));
        expect(array_diff($route->parameterNames(), array_keys($arguments)))->toBeEmpty($route->getName());
        $middleware = $route->gatherMiddleware();
        $url = match (true) {
            in_array('signed:relative', $middleware, true) => rtrim(config('app.url'), '/').URL::signedRoute($route->getName(), $arguments, absolute: false),
            in_array('signed', $middleware, true) => URL::signedRoute($route->getName(), $arguments),
            default => route($route->getName(), $arguments),
        };
        $response = $this->json($route->methods()[0], $url, [
            'status' => StatusEnum::SUSPENDED->value, 'is_active' => false,
        ]);
        expect($response->getStatusCode())->toBe(403, $route->getName());
        $response->assertForbidden();
    }

    Event::assertDispatchedTimes(TenantCreated::class, 1);
});

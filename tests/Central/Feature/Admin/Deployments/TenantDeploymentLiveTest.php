<?php

use App\Enums\Central\Deployments\StatusEnum;
use App\Models\Central\Deployments\TenantSchemaDeployment;
use App\Models\Central\Roles\Role;
use App\Models\Central\Tenants\Tenant;
use App\Models\User;
use Database\Seeders\Central\AuthorizationSeeder;
use Illuminate\Support\Facades\Event;
use Stancl\Tenancy\Events\TenantCreated;

test('live deployment views reflect persisted status and require permission', function (): void {
    $this->seed(AuthorizationSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(Role::findByName('root', 'central'));
    $other = User::factory()->create();
    Event::fake([TenantCreated::class]);
    $tenant = Tenant::factory()->create();
    $deployment = TenantSchemaDeployment::factory()->create([
        'tenant_id' => $tenant->id, 'status' => StatusEnum::PENDING,
    ]);

    $this->actingAs($other, 'central')->getJson(route('central.deployments.live'))->assertForbidden();
    $this->getJson(route('central.deployments.show-live', $deployment))->assertForbidden();

    $this->actingAs($admin, 'central')->getJson(route('central.deployments.live'))
        ->assertOk()->assertJsonStructure(['list', 'available', 'versions' => ['list', 'available']]);
    $this->getJson(route('central.deployments.show-live', $deployment))->assertOk();
    $deployment->update(['status' => StatusEnum::RUNNING, 'started_at' => now()]);

    $list = $this->getJson(route('central.deployments.live', ['search' => $tenant->shop_name]))->assertOk()->json('list');
    $detail = $this->getJson(route('central.deployments.show-live', $deployment))->assertOk()->json('detail');
    expect($list)->toContain('En cours', $tenant->shop_name);
    expect($detail)->toContain('En cours');
});

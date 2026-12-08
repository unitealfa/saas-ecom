<?php

use App\Enums\Central\Tenants\StatusEnum;
use App\Models\Central\Tenants\Tenant;
use App\Models\Central\Users\User;
use App\Services\Central\Subscriptions\QuotaChoices;
use App\Services\Central\Tenants\TenantProfileProjection;
use App\Services\Central\Tenants\TenantProvisioner;
use Tests\TestCase;

function provisionQuotaFixture(Tenant $shop): void
{
    $status = $shop->status;
    $name = $shop->database()->getName();
    register_shutdown_function(static fn () => TestCase::dropIsolatedMysqlDatabase($name));
    $shop->forceFill(['status' => StatusEnum::PROVISIONING])->save();
    app(TenantProvisioner::class)->provision($shop);
    $shop->refresh()->forceFill(['status' => $status])->save();
    app(TenantProfileProjection::class)->assertPrepared($shop, $shop->owner);
}
/** @param list<string> $shops */
function confirmQuotaFixture(User $owner, array $shops): void
{
    $flow = app(QuotaChoices::class);
    $page = $flow->page($owner);
    expect($page['stage'])->toBe('shops');
    $flow->save($owner, $page['version'], ['owner' => $shops]);
    foreach (['roles', 'members', 'products'] as $stage) {
        $page = $flow->page($owner);
        expect($page['stage'])->toBe($stage);
        $choices = [];
        foreach ($page['groups'] as $key => $group) {
            $enabled = array_keys(array_filter($group['items'], fn ($item) => $item['enabled']));
            $choices[$key] = $group['limit'] === null ? $enabled : array_slice($enabled, 0, $group['limit']);
        }
        $flow->save($owner, $page['version'], $choices);
    }
    $page = $flow->page($owner);
    expect($page['stage'])->toBe('confirm');
    $flow->finish($owner, $page['version']);
}

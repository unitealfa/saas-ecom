<?php

use App\Enums\Central\Tenants\StatusEnum as ShopStatus;
use App\Enums\Central\Users\StatusEnum;
use App\Enums\VerificationStatusEnum;
use App\Models\Central\Audit\Activity;
use App\Models\Central\Features\Feature;
use App\Models\Central\Plans\Plan;
use App\Models\Central\Plans\PlanFeature;
use App\Models\Central\Subscriptions\Subscription;
use App\Models\Central\Tenants\Tenant;
use App\Models\Tenant\Products\Product;
use App\Models\User;
use App\Services\Central\Subscriptions\QuotaChoices;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

it('preserves selections across stale forms and applies a product choice in its shop database', function () {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $reviewer = User::factory()->create();
    $owner = User::factory()->create(['status' => StatusEnum::ACTIVE, 'legal_verification_status' => VerificationStatusEnum::VERIFIED,
        'legal_verified_at' => now(), 'legal_profile_version' => 1, 'legal_verified_by_id' => $reviewer->id]);
    $plan = Plan::factory()->create();
    foreach (['shops', 'products'] as $code) {
        $feature = Feature::factory()->create(['code' => $code, 'quota_scope' => $code === 'shops' ? 1 : 2]);
        PlanFeature::factory()->create(['feature_id' => $feature->id, 'plan_id' => $plan->id,
            'is_active' => true, 'limit' => 1]);
    }
    $current = Subscription::factory()->create([
        'user_id' => $owner->id,
        'plan_id' => $plan->id,
    ]);
    $shop = Tenant::factory()->create(['user_id' => $owner->id]);
    try {
        $shop->forceFill(['status' => ShopStatus::ACTIVE])->save();
        $products = $shop->run(function () {
            return collect(['Premier', 'Second'])->map(fn ($name) => Product::forceCreate([
                'name' => $name, 'slug' => strtolower($name), 'type' => 1, 'status' => 1,
                'sale_unit' => 'pièce', 'allows_customization' => false, 'is_featured' => false, 'indexable' => false,
            ])->uuid)->all();
        });
        $flow = app(QuotaChoices::class);
        expect(DB::transaction(fn () => $flow->defer($owner, $current, $current->plan_id, $current)))->toBeTrue();
        $page = $flow->page($owner);
        expect($page['stage'])->toBe('shops');
        $flow->save($owner, $page['version'], ['owner' => [$shop->uuid]]);
        expect(fn () => $flow->save($owner, $page['version'], []))->toThrow(HttpException::class);
        foreach (['roles', 'members'] as $stage) {
            $page = $flow->page($owner);
            expect($page['stage'])->toBe($stage);
            $flow->save($owner, $page['version'], []);
        }
        $page = $flow->page($owner);
        expect(fn () => $flow->save($owner, $page['version'], [$shop->uuid => $products]))->toThrow(ValidationException::class);
        $flow->save($owner, $page['version'], [$shop->uuid => [$products[1]]]);
        expect($shop->run(fn () => Product::quotaCounted()->count()))->toBe(2);
        $version = $flow->page($owner)['version'];
        // Fail after the tenant write and before the central transaction commits.
        $interrupt = true;
        Activity::creating(function ($activity) use (&$interrupt) {
            if ($interrupt && $activity->event === 'merchant_quota_choices_applied') {
                throw new RuntimeException('interrupted finalization');
            }
        });
        expect(fn () => $flow->finish($owner, $version))->toThrow(RuntimeException::class, 'interrupted finalization');
        expect($shop->run(fn () => Product::quotaCounted()->count()))->toBe(2)
            ->and($flow->page($owner)['version'])->toBe($version);
        $interrupt = false;
        $flow->finish($owner, $version);
        expect($shop->run(fn () => Product::quotaCounted()->pluck('uuid')->all()))->toBe([$products[1]])
            ->and(DB::table('merchant_quota_choices')->where('user_id', $owner->id)->exists())->toBeFalse();
    } finally {
        tenancy()->end();
        TestCase::dropIsolatedMysqlDatabase($shop->database()->getName());
    }
});

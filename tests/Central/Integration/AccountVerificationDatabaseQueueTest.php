<?php

use App\Models\Central\Users\User;
use App\Notifications\Central\Auth\AccountVerification;
use App\Services\Central\Auth\AccountMailDelivery;
use Database\Seeders\Central\CountrySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

pest()->extend(TestCase::class);

test('real database queue encrypts persists and consumes verification jobs', function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $this->seed(CountrySeeder::class);
    config(['queue.account_mail_connection' => 'database', 'queue.connections.database.connection' => config('tenancy.database.central_connection')]);
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => null]);

    expect(app(AccountMailDelivery::class)->verification($user))->toBeTrue();
    $payload = DB::table('jobs')->sole()->payload;
    expect($payload)->not->toContain($user->email)->not->toContain($user->uuid);
    $job = Queue::connection('database')->pop('default');
    expect($job)->not->toBeNull();
    $job->fire();
    expect(DB::table('jobs')->count())->toBe(0);
    Notification::assertSentTo(User::findOrFail($user->id), AccountVerification::class);
});

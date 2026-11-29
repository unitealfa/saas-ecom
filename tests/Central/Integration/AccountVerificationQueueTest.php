<?php

use App\Enums\Central\Users\StatusEnum;
use App\Events\Central\Auth\AccountVerificationRequested;
use App\Listeners\Central\Auth\SendAccountVerification;
use App\Models\Central\Users\User;
use App\Notifications\Central\Auth\AccountVerification;
use App\Services\Central\Auth\AccountMailDelivery;
use Database\Seeders\Central\CountrySeeder;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Laravel\Fortify\Features;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\TestCase;

pest()->extend(TestCase::class);

beforeEach(function (): void {
    $this->artisan('migrate', ['--no-interaction' => true])->assertSuccessful();
    $this->seed(CountrySeeder::class);
});

test('verification dispatches one encrypted listener to the account mail queue', function (): void {
    config(['queue.account_mail_connection' => 'database', 'queue.connections.database.connection' => config('tenancy.database.central_connection')]);
    Queue::fake();
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => null]);

    expect(app(AccountMailDelivery::class)->verification($user))->toBeTrue();
    Queue::assertPushedOn('default', CallQueuedListener::class, fn ($job): bool => $job->class === SendAccountVerification::class && $job->shouldBeEncrypted && $job->tries === 3);
    Notification::assertNothingSent();
});

test('obsolete and expired verification requests never send mail', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => null]);
    $listener = new SendAccountVerification;
    $listener->send(new AccountVerificationRequested($user->uuid, $user->email, now()->subSecond()->timestamp));
    $listener->send(new AccountVerificationRequested($user->uuid, 'old@example.test', now()->addHour()->timestamp));
    Notification::assertNotSentTo(User::findOrFail($user->id), AccountVerification::class);
});

test('pending users receive a verification link tied to the original expiry and configured central domain', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => null, 'status' => StatusEnum::PENDING]);
    $expires = now()->addMinutes(20)->timestamp;
    $reloaded = User::where('uuid', $user->uuid)->where('email', $user->email)->first();
    expect($reloaded)->not->toBeNull();
    expect($reloaded->hasVerifiedEmail())->toBeFalse();
    expect($reloaded->status)->toBe(StatusEnum::PENDING);
    (new SendAccountVerification)->send(new AccountVerificationRequested($user->uuid, $user->email, $expires));
    Notification::assertSentTo($reloaded, AccountVerification::class, function ($notification) use ($reloaded, $expires): bool {
        $url = $notification->toMail($reloaded)->actionUrl;

        expect($url)->toStartWith(rtrim(config('app.url'), '/').'/')->toContain('expires='.$expires);
        expect(URL::hasValidSignature(Request::create($url)))->toBeTrue();

        return true;
    });
});

test('verified and suspended users receive no verification message', function (): void {
    Notification::fake();
    $verified = User::factory()->create(['email_verified_at' => now()]);
    $suspended = User::factory()->create(['email_verified_at' => null, 'status' => StatusEnum::SUSPENDED]);
    foreach ([$verified, $suspended] as $user) {
        (new SendAccountVerification)->send(new AccountVerificationRequested($user->uuid, $user->email, now()->addHour()->timestamp));
    }
    Notification::assertNothingSent();
});

test('notification can be constructed and sent to a pending account', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => null]);
    $user->notifyNow(new AccountVerification(now()->addHour()->timestamp));
    Notification::assertSentTo($user, AccountVerification::class);
});

test('sync verification is not sent during a transaction that rolls back', function (): void {
    config(['queue.account_mail_connection' => 'sync']);
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => null]);

    expect(fn () => DB::transaction(function () use ($user): void {
        expect(app(AccountMailDelivery::class)->verification($user))->toBeFalse();
        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class, 'rollback');
    Notification::assertNothingSent();
});

test('verification resend reports SMTP failure without verifying or disconnecting the account', function (): void {
    $this->skipUnlessFortifyHas(Features::emailVerification());
    config(['queue.account_mail_connection' => 'sync']);
    $user = User::factory()->unverified()->create(['status' => StatusEnum::PENDING]);
    $transport = Mockery::mock(TransportInterface::class);
    $transport->shouldReceive('send')->once()
        ->andThrow(new TransportException('private-smtp-secret'));
    Mail::mailer()->setSymfonyTransport($transport);
    Log::spy();

    $this->actingAs($user, 'central')->postJson(route('verification.send'))
        ->assertStatus(503)->assertJsonPath('message', 'L’e-mail n’a pas pu être envoyé. Réessayez dans quelques instants.')
        ->assertDontSee('private-smtp-secret');

    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
    $this->assertAuthenticatedAs($user, 'central');
});

test('verification resend sends a notification and repeated requests are throttled', function (): void {
    $this->skipUnlessFortifyHas(Features::emailVerification());
    config(['queue.account_mail_connection' => 'sync']);
    Notification::fake();
    $user = User::factory()->unverified()->create();
    $this->actingAs($user, 'central')->post(route('verification.send'))->assertSessionHasNoErrors();
    Notification::assertSentTo($user, VerifyEmail::class);
    foreach (range(1, 5) as $attempt) {
        $this->post(route('verification.send'));
    }
    $this->post(route('verification.send'))->assertTooManyRequests();
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

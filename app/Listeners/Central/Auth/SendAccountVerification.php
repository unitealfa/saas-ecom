<?php

namespace App\Listeners\Central\Auth;

use App\Enums\Central\Users\StatusEnum;
use App\Events\Central\Auth\AccountVerificationRequested;
use App\Models\Central\Users\User;
use App\Notifications\Central\Auth\AccountVerification;
use App\Services\AccountMailEvents;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;
use Throwable;

final class SendAccountVerification implements ShouldBeEncrypted, ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public int $timeout = 60;

    public function viaConnection(): string
    {
        return config('queue.account_mail_connection', 'sync');
    }

    public function viaQueue(): string
    {
        return 'default';
    }

    public function send(AccountVerificationRequested $event): void
    {
        try {
            if (tenancy()->initialized) {
                throw new RuntimeException('Unexpected tenant context.');
            }

            $user = User::where('uuid', $event->userUuid)->where('email', $event->email)->first();
        } catch (Throwable) {
            throw new RuntimeException('Account verification lookup failed.');
        }

        if ($user === null || $user->hasVerifiedEmail() || now()->getTimestamp() >= $event->expiresAt
            || ! in_array($user->status, [StatusEnum::ACTIVE, StatusEnum::PENDING, StatusEnum::REJECTED], true)) {
            return;
        }

        try {
            $user->notifyNow(new AccountVerification($event->expiresAt));
        } catch (Throwable) {
            $this->fail(new RuntimeException('Account verification delivery failed; SMTP outcome may be uncertain.'));
        }
    }

    public function failed(AccountVerificationRequested $event, Throwable $exception): void
    {
        AccountMailEvents::logFailure('central_verification', $exception);
    }
}

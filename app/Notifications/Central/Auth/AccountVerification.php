<?php

namespace App\Notifications\Central\Auth;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Routing\UrlGenerator;

final class AccountVerification extends VerifyEmail
{
    public function __construct(private readonly int $expiresAt) {}

    protected function verificationUrl($notifiable): string
    {
        $url = clone app(UrlGenerator::class);
        $url->forceRootUrl(rtrim(config('app.url'), '/'));

        return $url->temporarySignedRoute('verification.verify', CarbonImmutable::createFromTimestamp($this->expiresAt), [
            'id' => $notifiable->getKey(),
            'hash' => sha1($notifiable->getEmailForVerification()),
        ]);
    }
}

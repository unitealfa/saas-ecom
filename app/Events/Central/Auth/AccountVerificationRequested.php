<?php

namespace App\Events\Central\Auth;

final class AccountVerificationRequested
{
    public function __construct(
        public readonly string $userUuid,
        public readonly string $email,
        public readonly int $expiresAt,
    ) {}
}

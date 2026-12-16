<?php

namespace App\Services\Tenant\Products;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

/** The Algerian merchant enters local wall-clock times; storage remains UTC. */
final class PromotionSchedule
{
    public const string TIMEZONE = 'Africa/Algiers';

    public static function utc(?string $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone(self::TIMEZONE));
        if ($date === false || $date->format('Y-m-d\TH:i') !== $value) {
            throw ValidationException::withMessages([$field => 'Date locale invalide.']);
        }

        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}

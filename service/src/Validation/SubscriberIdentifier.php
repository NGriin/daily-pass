<?php

declare(strict_types=1);

namespace DailyPass\Validation;

use InvalidArgumentException;

final class SubscriberIdentifier
{
    public static function fromPhone(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\Atel:[0-9]{1,64}\z/', $value)) {
            throw new InvalidArgumentException('Expected tel: followed by digits');
        }
        return $value;
    }

    public static function fromValue(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[!-~]{1,128}\z/', $value)) {
            throw new InvalidArgumentException('Invalid subscriberId');
        }
        return str_starts_with($value, 'tel:') ? self::fromPhone($value) : $value;
    }
}

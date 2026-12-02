<?php

declare(strict_types=1);

namespace DailyPass\Validation;

use InvalidArgumentException;

final class BillingAmount
{
    public static function validate(string $value): string
    {
        if (!preg_match('/\A(?:0|[1-9][0-9]{0,9})\.[0-9]{2}\z/', $value) || $value === '0.00') {
            throw new InvalidArgumentException('Expected a positive amount with two decimals');
        }
        return $value;
    }
}

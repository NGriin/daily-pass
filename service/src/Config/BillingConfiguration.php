<?php

declare(strict_types=1);

namespace DailyPass\Config;

use DailyPass\Validation\BillingAmount;
use InvalidArgumentException;

final readonly class BillingConfiguration
{
    private function __construct(public string $dailyFee, public int $retryBaseSeconds) {}

    public static function fromEnvironment(): self
    {
        $fee = getenv('DAILY_FEE');
        $amount = BillingAmount::validate($fee === false ? '5.00' : $fee);
        $base = getenv('RETRY_BASE_SECONDS');
        if ($base !== false && (!ctype_digit($base) || (int) $base < 1)) {
            throw new InvalidArgumentException('RETRY_BASE_SECONDS must be a positive integer');
        }
        return new self($amount, min(3600, $base === false ? 60 : (int) $base));
    }
}

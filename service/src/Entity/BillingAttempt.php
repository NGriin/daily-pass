<?php

declare(strict_types=1);

namespace DailyPass\Entity;

final readonly class BillingAttempt
{
    public function __construct(
        public string $subscriberId,
        public string $externalTrxId,
        public int $number,
        public string $amount,
        public string $currency,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace DailyPass\Entity;

use JsonSerializable;

final readonly class Subscription implements JsonSerializable
{
    public function __construct(
        public string $subscriberId,
        public string $state,
        public int $generation,
        public ?string $carrierAction,
        public int $carrierAttempts,
        public ?string $lastCarrierCode,
        public ?string $nextRetryAt,
    ) {
    }

    public function canOptIn(): bool
    {
        return $this->state === 'INACTIVE' && $this->carrierAction === null;
    }

    public function jsonSerialize(): array
    {
        return [
            'subscriber_id' => $this->subscriberId,
            'state' => $this->state,
            'generation' => $this->generation,
            'carrier_action' => $this->carrierAction,
            'carrier_attempts' => $this->carrierAttempts,
            'last_carrier_code' => $this->lastCarrierCode,
            'next_retry_at' => $this->nextRetryAt,
        ];
    }
}

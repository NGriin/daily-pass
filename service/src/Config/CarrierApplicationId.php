<?php

declare(strict_types=1);

namespace DailyPass\Config;

use InvalidArgumentException;

final readonly class CarrierApplicationId
{
    public function __construct(public string $value) {}

    public static function fromEnvironment(): self
    {
        return new self(LocalSecrets::read('CARRIER_APP_ID', 'app-id'));
    }

    public function assertMatches(mixed $receivedId): void
    {
        if (!is_string($receivedId) || !hash_equals($this->value, $receivedId)) {
            throw new InvalidArgumentException('Unknown application');
        }
    }
}

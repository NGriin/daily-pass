<?php

declare(strict_types=1);

namespace DailyPass\Request;

use DailyPass\Config\CarrierApplicationId;
use DailyPass\Validation\SubscriberIdentifier;
use InvalidArgumentException;

final readonly class IncomingSmsRequest
{
    private function __construct(public string $subscriberId, public string $message)
    {
    }

    public static function fromPayload(array $payload, CarrierApplicationId $applicationId): self
    {
        $applicationId->assertMatches($payload['applicationId'] ?? null);
        $subscriberId = SubscriberIdentifier::fromValue($payload['sourceAddress'] ?? null);
        $message = $payload['message'] ?? null;
        if (!is_string($message) || trim($message) === '') {
            throw new InvalidArgumentException('A nonempty SMS message is required');
        }

        return new self($subscriberId, $message);
    }
}

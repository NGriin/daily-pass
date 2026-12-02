<?php

declare(strict_types=1);

namespace DailyPass\Request;

use DailyPass\Config\CarrierApplicationId;
use DailyPass\Validation\SubscriberIdentifier;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class SubscriptionNotificationRequest
{
    private function __construct(
        public string $subscriberId,
        public string $status,
        public string $occurredAt,
    ) {
    }

    public static function fromPayload(array $payload, CarrierApplicationId $applicationId): self
    {
        $applicationId->assertMatches($payload['applicationId'] ?? null);
        $subscriberId = SubscriberIdentifier::fromValue($payload['subscriberId'] ?? null);
        $status = $payload['status'] ?? null;
        if (!in_array($status, ['REGISTERED', 'UNREGISTERED', 'PENDING', 'CHARGE'], true)) {
            throw new InvalidArgumentException('Unsupported subscription notification status');
        }

        return new self($subscriberId, $status, self::eventTime($payload['timeStamp'] ?? null));
    }

    private static function eventTime(mixed $value): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Missing notification timeStamp');
        }
        if (preg_match('/^\d{14}$/D', $value)) {
            $time = DateTimeImmutable::createFromFormat('!YmdHis', $value, new DateTimeZone('UTC'));
        } elseif (preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value)) {
            try {
                $time = new DateTimeImmutable($value);
            } catch (\Exception) {
                throw new InvalidArgumentException('Invalid notification timeStamp');
            }
        } else {
            throw new InvalidArgumentException('Invalid notification timeStamp');
        }
        if ($time === false || DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidArgumentException('Invalid notification timeStamp');
        }

        return $time->format('Y-m-d H:i:s.uP');
    }
}

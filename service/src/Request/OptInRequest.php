<?php

declare(strict_types=1);

namespace DailyPass\Request;

use DailyPass\Validation\SubscriberIdentifier;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;

final readonly class OptInRequest
{
    private function __construct(public string $subscriberId) {}

    public static function fromHttp(Request $request): self
    {
        $data = JsonRequestBody::decode($request);
        if (array_key_exists('msisdn', $data) === array_key_exists('subscriberId', $data)) {
            throw new InvalidArgumentException('Supply exactly one subscriber identifier');
        }
        return new self(array_key_exists('msisdn', $data)
            ? SubscriberIdentifier::fromPhone($data['msisdn'])
            : SubscriberIdentifier::fromValue($data['subscriberId']));
    }
}

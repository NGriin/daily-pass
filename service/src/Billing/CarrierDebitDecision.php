<?php

declare(strict_types=1);

namespace DailyPass\Billing;

final readonly class CarrierDebitDecision
{
    public const MAX_ATTEMPTS = 3;

    private function __construct(
        public string $state,
        public string $code,
        public ?string $reference = null,
    ) {
    }

    /** A null response means the carrier may already have processed this key. */
    public static function classify(string $key, ?array $response, int $attempt): self
    {
        if ($response === null) {
            return new self($attempt < self::MAX_ATTEMPTS ? 'RETRY' : 'REVIEW', 'UNKNOWN');
        }

        $code = $response['statusCode'] ?? null;
        if (!is_string($code) || !preg_match('/\A[A-Z][0-9]{4}\z/', $code)) {
            return new self('REVIEW', 'INVALID_RESPONSE');
        }
        $matches = ($response['externalTrxId'] ?? null) === $key;
        if (array_key_exists('externalTrxId', $response) && !$matches) {
            return new self('REVIEW', $code);
        }
        $reference = $response['referenceId'] ?? null;
        if (!$matches || !is_string($reference) || !preg_match('/\A[\x21-\x7e]{1,128}\z/', $reference)) {
            $reference = null;
        }

        return match ($code) {
            'S1000' => new self($reference === null ? 'REVIEW' : 'PAID', $code, $reference),
            'E1326', 'E1318' => new self($attempt < self::MAX_ATTEMPTS ? 'RETRY' : 'EXHAUSTED', $code),
            'E1308' => new self('SUSPENDED', $code),
            default => new self('REVIEW', $code, $reference),
        };
    }
}

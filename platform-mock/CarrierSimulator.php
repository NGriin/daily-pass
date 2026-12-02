<?php

declare(strict_types=1);

final class RequestError extends RuntimeException {}

/**
 * @throws DateMalformedStringException
 */
function timestamp(): string
{
    return new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
}

final readonly class CarrierSimulator
{
    public const CODES = [
        'S1000' => 'Request was successfully processed',
        'E1326' => 'Insufficient balance',
        'E1318' => 'Transaction limit exceeded',
        'E1308' => 'Permanent charging error',
        'E1337' => 'Duplicate request',
    ];

    public function __construct(private CarrierLedgerRepository $ledger) {}

    public function charge(string $key, string $subscriber, string $amount, string $currency): array
    {
        [$response, $delayMs, $lose] = $this->ledger->transaction(
            fn () => $this->settleDebit($key, $subscriber, $amount, $currency),
            immediate: true
        );
        usleep(1000 * $delayMs);
        if ($lose) {
            throw new RequestError('Simulated upstream response loss', 503);
        }
        return $response;
    }

    private function settleDebit(string $key, string $subscriber, string $amount, string $currency): array
    {
        $last = $this->ledger->lastAttempt($key);
        if ($last && ($subscriber !== $last['subscriberId'] || $amount !== $last['amount'] || $currency !== $last['currency'])) {
            throw new RequestError('The transaction key already belongs to a different request', 409);
        }
        $booked = $this->ledger->bookedDebit($key);
        $config = $this->ledger->debitConfiguration($subscriber);
        $now = timestamp();
        $lose = false;
        if ($booked) {
            $code = 'E1337';
        } elseif ($last && in_array($last['statusCode'], ['E1308', 'E1337'], true)) {
            $code = $last['statusCode'];
        } else {
            $queue = $config['codes'] ?? [];
            $code = array_shift($queue) ?? 'S1000';
            $lose = $code === 'S1000' && !empty($config['loseResponse']);
            if ($config) {
                $this->ledger->configureDebits($subscriber, $queue, $config['loseResponse'] && !$lose, $config['delayMs']);
            }
            if ($code === 'S1000') {
                $booked = [
                    'referenceId' => bin2hex(random_bytes(12)),
                    'internalTrxId' => bin2hex(random_bytes(16)),
                    'timeStamp' => $now,
                ];
                $this->ledger->recordDebit($key, $subscriber, $amount, $currency, $booked);
            }
        }
        $this->ledger->recordAttempt($key, $subscriber, $amount, $currency, $booked['referenceId'] ?? null, $code, $now);
        $response = [
            'statusCode' => $code, 'statusDetail' => self::CODES[$code], 'externalTrxId' => $key,
            'timeStamp' => $booked['timeStamp'] ?? $now,
        ];
        if ($booked) {
            $response['referenceId'] = $booked['referenceId'];
            $response['internalTrxId'] = $booked['internalTrxId'];
        }
        return [$response, $config['delayMs'] ?? 0, $lose];
    }

    public function subscription(string $subscriber, string $action): array
    {
        $state = $action === '1' ? 'REGISTERED' : 'UNREGISTERED';
        $requestId = $this->ledger->recordSubscription($subscriber, $action, $state, timestamp());
        return ['version' => '1.0', 'requestId' => $requestId, 'subscriptionStatus' => $state];
    }

    public function sms(array $subscribers, string $source, string $message): array
    {
        $requestId = $this->ledger->recordSms($subscribers, $source, $message, timestamp());
        return ['version' => '1.0', 'requestId' => $requestId];
    }
}

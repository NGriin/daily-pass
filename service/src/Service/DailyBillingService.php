<?php

declare(strict_types=1);

namespace DailyPass\Service;

use DailyPass\Billing\CarrierDebitDecision;
use DailyPass\Carrier\CarrierApiClient;
use DailyPass\Carrier\CarrierRequestException;
use DailyPass\Config\BillingConfiguration;
use DailyPass\Database\TransactionManager;
use DailyPass\Entity\BillingAttempt;
use DailyPass\Repository\BillingRepository;
use DailyPass\Repository\SmsOutboxRepository;
use DailyPass\Repository\SubscriberLockRepository;

final readonly class DailyBillingService
{
    public function __construct(
        private BillingRepository $billing,
        private SubscriberLockRepository $locks,
        private SmsOutboxRepository $outbox,
        private CarrierApiClient $carrier,
        private TransactionManager $transactions,
        private BillingConfiguration $config,
    ) {}

    public function run(): array
    {
        $day = $this->billing->currentBillingDay();
        return $this->process($day, $this->billing->requestRun($day));
    }

    public function retryDue(): array
    {
        $day = $this->billing->currentBillingDay();
        return $this->process($day, $this->billing->pendingRun($day));
    }

    private function process(string $day, ?int $request): array
    {
        $retriesOnly = $request === null;
        $summary = array_fill_keys([
            'attempted', 'paid', 'retry', 'suspended', 'review', 'exhausted', 'skipped', 'throttled',
        ], 0);
        foreach ($this->billing->candidates($day, $retriesOnly) as $subscriber) {
            $id = $subscriber['subscriber_id'];
            // STOP holds this same session lock for its whole state transition.
            [$outcome, $pause] = $this->locks->withSubscriberLock(
                $id,
                fn () => $this->charge($id, $subscriber['generation'], $day, $retriesOnly)
            );
            ++$summary[$outcome];
            if ($outcome !== 'skipped' && $outcome !== 'throttled') {
                ++$summary['attempted'];
            }
            if ($pause) {
                if ($outcome !== 'throttled') {
                    ++$summary['throttled'];
                }
                return $summary;
            }
        }

        if ($request !== null) {
            $this->billing->completeRun($day, $request);
        }
        return $summary;
    }

    private function charge(string $id, int|string $generation, string $day, bool $retriesOnly): array
    {
        if ($this->billing->isThrottled()) {
            return ['throttled', true];
        }
        // Commit the attempt before sending so a crash consumes this slot and leaves a queryable outcome.
        $attempt = $this->transactions->run(fn () => $this->reserveAttempt($id, $generation, $day, $retriesOnly));
        if ($attempt === null) {
            return ['skipped', false];
        }

        try {
            $response = $this->carrier->call('/caas/direct/debit', [
                'externalTrxId' => $attempt->externalTrxId,
                'subscriberId' => $attempt->subscriberId,
                'paymentInstrumentName' => 'Mobile Account',
                'amount' => $attempt->amount,
                'currency' => $attempt->currency,
            ]);
        } catch (CarrierRequestException) {
            $response = null;
        }
        $decision = CarrierDebitDecision::classify($attempt->externalTrxId, $response, $attempt->number);
        $this->transactions->run(function () use ($attempt, $decision): void {
            $delay = $this->backoff($attempt->number);
            $this->billing->finishAttempt($attempt, $decision, $delay);

            if ($decision->state === 'PAID') {
                $this->outbox->enqueue(
                    "receipt-{$attempt->externalTrxId}",
                    $attempt->subscriberId,
                    "Daily Pass: charged {$attempt->amount} {$attempt->currency}. Reference: {$decision->reference}."
                );
            } elseif ($decision->state === 'SUSPENDED') {
                $this->billing->suspendSubscriber($attempt->subscriberId);
            }
            if ($decision->code === 'E1318') {
                $this->billing->extendThrottle($delay);
            }
        });

        return [strtolower($decision->state), $decision->code === 'E1318'];
    }

    private function reserveAttempt(string $id, int|string $generation, string $day, bool $retriesOnly): ?BillingAttempt
    {
        if (!$this->billing->lockActiveSubscriberForDay($id, $generation, $day)) {
            return null;
        }
        if (!$retriesOnly) {
            // The same key survives reconsent and fee changes within a UTC day.
            $key = hash('sha256', "daily-pass/v1\0".$id."\0".$day);
            $this->billing->openDailyCharge($id, $generation, $day, $key, $this->config->dailyFee);
        }
        $attempt = $this->billing->nextDueAttempt($id, $generation, $day, CarrierDebitDecision::MAX_ATTEMPTS);
        if ($attempt !== null) {
            $state = $attempt->number === CarrierDebitDecision::MAX_ATTEMPTS ? 'REVIEW' : 'RETRY';
            $this->billing->startAttempt($attempt, $state, $this->backoff($attempt->number));
        }
        return $attempt;
    }

    private function backoff(int $attempt): int
    {
        return min(3600, $this->config->retryBaseSeconds * 2 ** ($attempt - 1));
    }
}

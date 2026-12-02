<?php

declare(strict_types=1);

namespace DailyPass\Service;

use DailyPass\Carrier\CarrierApiClient;
use DailyPass\Carrier\CarrierRequestException;
use DailyPass\Database\TransactionManager;
use DailyPass\Entity\Subscription;
use DailyPass\Repository\SmsOutboxRepository;
use DailyPass\Repository\SubscriberLockRepository;
use DailyPass\Repository\SubscriptionRepository;
use DailyPass\Request\IncomingSmsRequest;
use DailyPass\Request\SubscriptionNotificationRequest;
use DailyPass\Validation\SubscriberIdentifier;
use LogicException;

final readonly class SubscriptionService
{
    private const ACK = ['statusCode' => 'S1000', 'statusDetail' => 'Success'];

    public function __construct(
        private SubscriptionRepository $subscriptions,
        private SubscriberLockRepository $locks,
        private SmsOutboxRepository $outbox,
        private CarrierApiClient $carrier,
        private TransactionManager $transactions,
    ) {
    }

    public function status(string $subscriberId): ?Subscription
    {
        return $this->subscriptions->find(SubscriberIdentifier::fromValue($subscriberId));
    }

    public function optIn(string $subscriberId): Subscription
    {
        $id = SubscriberIdentifier::fromValue($subscriberId);
        return $this->locks->withSubscriberLock($id, function () use ($id): Subscription {
            $current = $this->subscriptions->find($id);
            if ($current === null || $current->canOptIn()) {
                $this->subscriptions->startOptIn($id);
            }
            $this->sendDueCarrierAction($id);
            return $this->subscriptions->find($id) ?? throw new LogicException('Subscription missing after opt-in');
        });
    }

    public function receiveSms(IncomingSmsRequest $sms): array
    {
        if (strcasecmp(trim($sms->message), 'STOP') !== 0) {
            return self::ACK;
        }

        $id = $sms->subscriberId;
        $this->locks->withSubscriberLock($id, function () use ($id): void {
            // Commit the charging bar and its SMS together before contacting the carrier.
            $this->transactions->run(function () use ($id): void {
                $generation = $this->subscriptions->stop($id);
                if ($generation !== null) {
                    $this->queueGoodbyeSms($id, $generation);
                }
            });
            $this->sendDueCarrierAction($id);
        });
        return self::ACK;
    }

    public function receiveNotification(SubscriptionNotificationRequest $notification): array
    {
        if ($notification->status === 'PENDING' || $notification->status === 'CHARGE') {
            return self::ACK;
        }
        $this->locks->withSubscriberLock($notification->subscriberId, function () use ($notification): void {
            $this->transactions->run(fn () => $this->applyNotification($notification));
        });
        return self::ACK;
    }

    private function applyNotification(SubscriptionNotificationRequest $notification): void
    {
        $id = $notification->subscriberId;
        $time = $notification->occurredAt;
        if (!$this->subscriptions->recordNotificationOnce($id, $notification->status, $time)) {
            return;
        }
        if ($notification->status === 'REGISTERED') {
            $generation = $this->subscriptions->applyRegistration($id, $time);
            if ($generation !== null) {
                $this->queueWelcomeSms($id, $generation);
            }
            return;
        }
        $generation = $this->subscriptions->applyUnregistration($id, $time);
        if ($generation !== null && $generation > 0) {
            $this->queueGoodbyeSms($id, $generation);
        }
    }

    public function recover(): void
    {
        foreach ($this->subscriptions->findDueSubscriberIds() as $id) {
            $this->locks->withSubscriberLock($id, fn () => $this->sendDueCarrierAction($id));
        }
    }

    /** Caller holds the subscriber lock across the durable reservation and the carrier request. */
    private function sendDueCarrierAction(string $id): void
    {
        $job = $this->subscriptions->reserveDueCarrierAction($id);
        if ($job === null) {
            return;
        }
        try {
            $reply = $this->carrier->call('/subscription/send', [
                'version' => '1.0',
                'action' => $job->carrierAction,
                'subscriberId' => $id,
            ]);
        } catch (CarrierRequestException) {
            return;
        }

        $code = $reply['statusCode'];
        if ($code !== 'S1000') {
            $this->subscriptions->recordCarrierFailure($id, $code, in_array($code, ['E1318', 'E1326'], true));
            return;
        }
        $isOptIn = $job->carrierAction === '1';
        $expectedStatus = $isOptIn ? 'REGISTERED' : 'UNREGISTERED';
        if (($reply['subscriptionStatus'] ?? null) !== $expectedStatus) {
            return;
        }
        $this->transactions->run(function () use ($id, $isOptIn, $job): void {
            $this->subscriptions->confirmCarrierAction($id, $isOptIn ? 'ACTIVE' : 'INACTIVE');
            if ($isOptIn) {
                $this->queueWelcomeSms($id, $job->generation);
            }
        });
    }

    private function queueWelcomeSms(string $id, int $generation): void
    {
        $this->outbox->enqueue("welcome:$generation:$id", $id, 'Welcome to Daily Pass. Text STOP to cancel.');
    }

    private function queueGoodbyeSms(string $id, int $generation): void
    {
        $this->outbox->enqueue("goodbye:$generation:$id", $id, 'Daily Pass is stopped. Goodbye.');
    }
}

<?php

declare(strict_types=1);

namespace DailyPass\Repository;

use DailyPass\Entity\Subscription;
use Doctrine\DBAL\Connection;

final readonly class SubscriptionRepository
{
    public function __construct(private Connection $db)
    {
    }

    public function assertReady(): void
    {
        $this->db->fetchOne('SELECT 1 FROM subscribers LIMIT 1');
    }

    public function find(string $subscriberId): ?Subscription
    {
        $row = $this->db->fetchAssociative('SELECT * FROM subscribers WHERE subscriber_id = ?', [$subscriberId]);
        return $row === false ? null : $this->subscriptionFromRow($row);
    }

    public function startOptIn(string $subscriberId): void
    {
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO subscribers (subscriber_id, state, generation, carrier_action, next_retry_at)
            VALUES (?, 'PENDING', 1, '1', CURRENT_TIMESTAMP)
            ON CONFLICT (subscriber_id) DO UPDATE SET
                state = 'PENDING', generation = subscribers.generation + 1, intent_since = CURRENT_TIMESTAMP,
                carrier_action = '1', carrier_attempts = 0, last_carrier_code = NULL,
                next_retry_at = CURRENT_TIMESTAMP
            SQL, [$subscriberId]);
    }

    public function stop(string $subscriberId): ?int
    {
        $generation = $this->db->fetchOne(<<<'SQL'
            INSERT INTO subscribers (subscriber_id, state, generation, carrier_action, next_retry_at)
            VALUES (?, 'INACTIVE', 0, '0', CURRENT_TIMESTAMP)
            ON CONFLICT (subscriber_id) DO UPDATE SET
                state = 'INACTIVE', intent_since = CURRENT_TIMESTAMP, carrier_action = '0',
                carrier_attempts = 0, last_carrier_code = NULL, next_retry_at = CURRENT_TIMESTAMP
            WHERE subscribers.state <> 'INACTIVE'
            RETURNING generation
            SQL, [$subscriberId]);
        return $generation === false ? null : (int) $generation;
    }

    public function recordNotificationOnce(string $subscriberId, string $status, string $occurredAt): bool
    {
        $inserted = $this->db->executeStatement(<<<'SQL'
            INSERT INTO subscription_events (subscriber_id, status, occurred_at) VALUES (?, ?, ?)
            ON CONFLICT DO NOTHING
            SQL, [$subscriberId, $status, $occurredAt]);
        return (int) $inserted !== 0;
    }

    public function applyRegistration(string $subscriberId, string $occurredAt): ?int
    {
        $generation = $this->db->fetchOne(<<<'SQL'
            INSERT INTO subscribers (subscriber_id, state, generation, intent_since)
            VALUES (?, 'ACTIVE', 1, ?)
            ON CONFLICT (subscriber_id) DO UPDATE SET
                state = 'ACTIVE', carrier_action = NULL, last_carrier_code = 'S1000', next_retry_at = NULL
            WHERE subscribers.state = 'PENDING' AND EXCLUDED.intent_since >= subscribers.intent_since
                AND (subscribers.last_unregistered_at IS NULL
                    OR EXCLUDED.intent_since > subscribers.last_unregistered_at)
            RETURNING generation
            SQL, [$subscriberId, $occurredAt]);
        return $generation === false ? null : (int) $generation;
    }

    public function applyUnregistration(string $subscriberId, string $occurredAt): ?int
    {
        // Keep revocations that precede registration. A same-second revocation wins.
        $generation = $this->db->fetchOne(<<<'SQL'
            INSERT INTO subscribers (subscriber_id, state, generation, intent_since, last_unregistered_at)
            VALUES (?, 'INACTIVE', 0, ?, ?)
            ON CONFLICT (subscriber_id) DO UPDATE SET
                state = 'INACTIVE', last_unregistered_at = EXCLUDED.last_unregistered_at,
                carrier_action = NULL, last_carrier_code = 'S1000', next_retry_at = NULL
            WHERE EXCLUDED.last_unregistered_at >= date_trunc('second', subscribers.intent_since)
                AND (subscribers.last_unregistered_at IS NULL
                    OR EXCLUDED.last_unregistered_at > subscribers.last_unregistered_at)
            RETURNING generation
            SQL, [$subscriberId, $occurredAt, $occurredAt]);
        return $generation === false ? null : (int) $generation;
    }

    /** @return list<string> */
    public function findDueSubscriberIds(): array
    {
        return $this->db->fetchFirstColumn(<<<'SQL'
            SELECT subscriber_id FROM subscribers
            WHERE next_retry_at <= CURRENT_TIMESTAMP ORDER BY next_retry_at LIMIT 100
            SQL);
    }

    public function reserveDueCarrierAction(string $subscriberId): ?Subscription
    {
        // PostgreSQL uses the pre-update attempt count to schedule recovery before carrier I/O.
        $row = $this->db->fetchAssociative(<<<'SQL'
            UPDATE subscribers SET carrier_attempts = carrier_attempts + 1, last_carrier_code = 'UNCONFIRMED',
                next_retry_at = CASE carrier_attempts
                    WHEN 0 THEN CURRENT_TIMESTAMP + INTERVAL '5 seconds'
                    WHEN 1 THEN CURRENT_TIMESTAMP + INTERVAL '30 seconds'
                    ELSE NULL END
            WHERE subscriber_id = ? AND next_retry_at <= CURRENT_TIMESTAMP
            RETURNING *
            SQL, [$subscriberId]);
        return $row === false ? null : $this->subscriptionFromRow($row);
    }

    public function recordCarrierFailure(string $subscriberId, string $code, bool $retryable): void
    {
        $changes = ['last_carrier_code' => $code];
        if (!$retryable) {
            $changes['next_retry_at'] = null;
        }
        $this->db->update('subscribers', $changes, ['subscriber_id' => $subscriberId]);
    }

    public function confirmCarrierAction(string $subscriberId, string $state): void
    {
        $this->db->update('subscribers', [
            'state' => $state,
            'carrier_action' => null,
            'next_retry_at' => null,
            'last_carrier_code' => 'S1000',
        ], ['subscriber_id' => $subscriberId]);
    }

    private function subscriptionFromRow(array $row): Subscription
    {
        return new Subscription(
            $row['subscriber_id'],
            $row['state'],
            (int) $row['generation'],
            $row['carrier_action'],
            (int) $row['carrier_attempts'],
            $row['last_carrier_code'],
            $row['next_retry_at'],
        );
    }
}

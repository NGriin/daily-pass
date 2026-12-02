<?php

declare(strict_types=1);

namespace DailyPass\Repository;

use DailyPass\Entity\OutboxMessage;
use Doctrine\DBAL\Connection;

final readonly class SmsOutboxRepository
{
    public function __construct(private Connection $db) {}

    public function enqueue(string $eventKey, string $subscriberId, string $message): void
    {
        $this->db->executeStatement(
            'INSERT INTO sms_outbox(event_key, subscriber_id, message) VALUES (?, ?, ?)
             ON CONFLICT (event_key) DO NOTHING', [$eventKey, $subscriberId, $message]
        );
    }

    public function reserveNext(): ?OutboxMessage
    {
        // Reserve before I/O. The lease exceeds the carrier client's five-second deadline.
        $row = $this->db->fetchAssociative(<<<'SQL'
            UPDATE sms_outbox SET attempts=attempts+1, due_at=now()+interval '30 seconds'
            WHERE id=(
                SELECT item.id FROM sms_outbox item
                WHERE item.sent_at IS NULL AND item.failed_at IS NULL AND item.attempts<5 AND item.due_at<=now()
                  AND NOT EXISTS (
                    SELECT 1 FROM sms_outbox earlier WHERE earlier.subscriber_id=item.subscriber_id
                      AND earlier.id<item.id AND earlier.sent_at IS NULL AND earlier.failed_at IS NULL
                      AND (earlier.attempts<5 OR earlier.due_at>now())
                  )
                ORDER BY item.id LIMIT 1 FOR UPDATE SKIP LOCKED
            ) RETURNING id,subscriber_id,message,attempts
            SQL);
        return $row === false ? null : new OutboxMessage(
            (int) $row['id'], $row['subscriber_id'], $row['message'], (int) $row['attempts']
        );
    }

    public function markSent(OutboxMessage $message): void
    {
        $this->db->executeStatement(
            "UPDATE sms_outbox SET sent_at=now(), last_code='S1000' WHERE id=? AND attempts=?",
            [$message->id, $message->attempts]
        );
    }

    public function recordFailure(OutboxMessage $message, string $code, int $delay, bool $retry): void
    {
        $this->db->executeStatement(
            "UPDATE sms_outbox SET last_code=?, due_at=now()+CAST(? AS integer)*interval '1 second',
                failed_at=CASE WHEN CAST(? AS integer)=1 THEN NULL ELSE now() END WHERE id=? AND attempts=?",
            [$code, $delay, (int) $retry, $message->id, $message->attempts]
        );
    }
}

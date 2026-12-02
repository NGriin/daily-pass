<?php

declare(strict_types=1);

namespace DailyPass\Repository;

use DailyPass\Billing\CarrierDebitDecision;
use DailyPass\Entity\BillingAttempt;
use Doctrine\DBAL\Connection;

final readonly class BillingRepository
{
    private const PAGE_SIZE = 100;

    public function __construct(private Connection $db)
    {
    }

    public function currentBillingDay(): string
    {
        return $this->db->fetchOne("SELECT (now() AT TIME ZONE 'UTC')::date");
    }

    public function requestRun(string $day): int
    {
        return (int) $this->db->fetchOne(<<<'SQL'
            INSERT INTO billing_runs (billing_day) VALUES (?) ON CONFLICT (billing_day)
            DO UPDATE SET pending=true, request_no=billing_runs.request_no+1 RETURNING request_no
            SQL, [$day]);
    }

    public function pendingRun(string $day): ?int
    {
        $request = $this->db->fetchOne('SELECT request_no FROM billing_runs WHERE billing_day=? AND pending', [$day]);
        return $request === false ? null : (int) $request;
    }

    public function completeRun(string $day, int $request): void
    {
        $this->db->executeStatement(
            'UPDATE billing_runs SET pending=false WHERE billing_day=? AND request_no=?',
            [$day, $request]
        );
    }

    /** @return iterable<array{subscriber_id: string, generation: int|string}> */
    public function candidates(string $day, bool $retriesOnly): iterable
    {
        if ($retriesOnly) {
            $sql = <<<'SQL'
                SELECT s.subscriber_id, s.generation
                FROM billing_days d JOIN subscribers s USING (subscriber_id)
                WHERE d.billing_day = ? AND d.status = 'RETRY' AND d.next_attempt_at <= now()
                  AND s.state = 'ACTIVE' AND d.generation = s.generation AND s.subscriber_id > ?
                SQL;
        } else {
            $sql = <<<'SQL'
                SELECT s.subscriber_id, s.generation FROM subscribers s
                LEFT JOIN billing_days d ON d.subscriber_id=s.subscriber_id AND d.billing_day=?
                WHERE s.state='ACTIVE' AND s.subscriber_id > ?
                  AND (d.external_trx_id IS NULL OR
                    (d.generation=s.generation AND d.status='RETRY' AND d.next_attempt_at<=now()))
                SQL;
        }
        $sql .= ' ORDER BY s.subscriber_id LIMIT '.self::PAGE_SIZE;
        $cursor = '';
        do {
            $rows = $this->db->fetchAllAssociative($sql, [$day, $cursor]);
            foreach ($rows as $row) {
                $cursor = $row['subscriber_id'];
                yield $row;
            }
        } while (count($rows) === self::PAGE_SIZE);
    }

    public function isThrottled(): bool
    {
        return $this->db->fetchOne('SELECT 1 FROM billing_throttle WHERE until_at > now()') !== false;
    }

    public function extendThrottle(int $delay): void
    {
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO billing_throttle (until_at) VALUES (now() + CAST(? AS integer) * interval '1 second')
            ON CONFLICT (singleton) DO UPDATE SET until_at = greatest(billing_throttle.until_at, EXCLUDED.until_at)
            SQL, [$delay]);
    }

    public function lockActiveSubscriberForDay(string $id, int|string $generation, string $day): bool
    {
        return $this->db->fetchOne(<<<'SQL'
            SELECT 1 FROM subscribers WHERE subscriber_id = ? AND generation = ? AND state = 'ACTIVE'
              AND (now() AT TIME ZONE 'UTC')::date = CAST(? AS date)
            FOR UPDATE
            SQL, [$id, $generation, $day]) !== false;
    }

    public function openDailyCharge(string $id, int|string $generation, string $day, string $key, string $amount): void
    {
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO billing_days (subscriber_id, generation, billing_day, external_trx_id, amount, currency)
            VALUES (?, ?, ?, ?, ?, 'XTS') ON CONFLICT (subscriber_id, billing_day) DO NOTHING
            SQL, [$id, $generation, $day, $key, $amount]);
    }

    public function nextDueAttempt(string $id, int|string $generation, string $day, int $maxAttempts): ?BillingAttempt
    {
        $payment = $this->db->fetchAssociative(<<<'SQL'
            SELECT external_trx_id, attempt_count, amount, currency FROM billing_days
            WHERE subscriber_id = ? AND billing_day = ? AND generation = ? AND status = 'RETRY'
              AND attempt_count < ? AND (next_attempt_at IS NULL OR next_attempt_at <= now())
            FOR UPDATE
            SQL, [$id, $day, $generation, $maxAttempts]);
        if ($payment === false) {
            return null;
        }
        return new BillingAttempt(
            $id,
            $payment['external_trx_id'],
            (int) $payment['attempt_count'] + 1,
            $payment['amount'],
            $payment['currency'],
        );
    }

    public function startAttempt(BillingAttempt $attempt, string $state, int $delay): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE billing_days SET attempt_count = ?, status = ?,
                next_attempt_at = CASE WHEN ? = 'RETRY' THEN now() + CAST(? AS integer) * interval '1 second' END
            WHERE external_trx_id = ?
            SQL, [$attempt->number, $state, $state, $delay, $attempt->externalTrxId]);
        $this->db->executeStatement(
            'INSERT INTO billing_attempts (external_trx_id, attempt_no) VALUES (?, ?)',
            [$attempt->externalTrxId, $attempt->number]
        );
    }

    public function finishAttempt(BillingAttempt $attempt, CarrierDebitDecision $decision, int $delay): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE billing_attempts SET finished_at = now(), status_code = ?, reference_id = ?
            WHERE external_trx_id = ? AND attempt_no = ?
            SQL, [$decision->code, $decision->reference, $attempt->externalTrxId, $attempt->number]);
        $this->db->executeStatement(<<<'SQL'
            UPDATE billing_days SET status = ?, reference_id = ?,
                next_attempt_at = CASE WHEN ? = 'RETRY' THEN now() + CAST(? AS integer) * interval '1 second' END
            WHERE external_trx_id = ?
            SQL, [$decision->state, $decision->reference, $decision->state, $delay, $attempt->externalTrxId]);
    }

    public function suspendSubscriber(string $id): void
    {
        $this->db->executeStatement("UPDATE subscribers SET state = 'SUSPENDED' WHERE subscriber_id = ?", [$id]);
    }

    public function history(string $id): array
    {
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            WITH payments AS (
                SELECT d.*,
                    CASE WHEN d.status = 'RETRY' AND (
                        d.billing_day < (now() AT TIME ZONE 'UTC')::date OR
                        s.state <> 'ACTIVE' OR s.generation <> d.generation
                    ) THEN CASE
                        WHEN last_attempt.status_code = 'UNKNOWN' THEN 'REVIEW'
                        WHEN s.state <> 'ACTIVE' OR s.generation <> d.generation THEN 'CANCELLED'
                        ELSE 'EXHAUSTED'
                    END ELSE d.status END AS effective_status
                FROM billing_days d JOIN subscribers s USING (subscriber_id)
                JOIN billing_attempts last_attempt
                  ON last_attempt.external_trx_id = d.external_trx_id AND last_attempt.attempt_no = d.attempt_count
                WHERE d.subscriber_id = ?
            )
            SELECT billing_day, external_trx_id, amount, currency, effective_status AS status,
                reference_id, attempt_count, CASE WHEN effective_status = 'RETRY' THEN next_attempt_at END AS next_attempt_at,
                (SELECT json_agg(json_build_object(
                    'attempt_no', a.attempt_no, 'started_at', a.started_at, 'finished_at', a.finished_at,
                    'status_code', a.status_code, 'reference_id', a.reference_id
                ) ORDER BY a.attempt_no) FROM billing_attempts a WHERE a.external_trx_id = p.external_trx_id) AS attempts
            FROM payments p ORDER BY billing_day DESC
            SQL, [$id]);
        foreach ($rows as &$row) {
            $row['attempt_count'] = (int) $row['attempt_count'];
            $row['attempts'] = json_decode($row['attempts'], true, flags: JSON_THROW_ON_ERROR);
        }
        return $rows;
    }
}

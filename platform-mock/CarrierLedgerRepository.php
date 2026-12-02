<?php

declare(strict_types=1);

final readonly class CarrierLedgerRepository
{
    public function __construct(private PDO $db) {}

    public function transaction(callable $work, bool $immediate = false): mixed
    {
        $this->db->exec($immediate ? 'BEGIN IMMEDIATE' : 'BEGIN');
        try {
            $result = $work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    public function configureDebits(string $subscriber, array $codes, bool $loseResponse, int $delayMs): void
    {
        $this->query(
            'INSERT INTO debit_config (subscriberId, codes, loseResponse, delayMs) VALUES (?, ?, ?, ?)
             ON CONFLICT(subscriberId) DO UPDATE SET codes = excluded.codes,
                 loseResponse = excluded.loseResponse, delayMs = excluded.delayMs',
            [$subscriber, json_encode($codes, JSON_THROW_ON_ERROR), (int) $loseResponse, $delayMs]
        );
    }

    public function debitConfiguration(string $subscriber): ?array
    {
        $row = $this->query('SELECT * FROM debit_config WHERE subscriberId = ?', [$subscriber])->fetch();
        if ($row === false) {
            return null;
        }
        return [
            'codes' => json_decode($row['codes'], true, flags: JSON_THROW_ON_ERROR),
            'loseResponse' => (bool) $row['loseResponse'],
            'delayMs' => (int) $row['delayMs'],
        ];
    }

    public function lastAttempt(string $key): ?array
    {
        $row = $this->query(
            'SELECT subscriberId, amount, currency, statusCode FROM attempts
              WHERE externalTrxId = ? ORDER BY id DESC LIMIT 1', [$key]
        )->fetch();
        return $row === false ? null : $row;
    }

    public function bookedDebit(string $key): ?array
    {
        $row = $this->query('SELECT * FROM debits WHERE externalTrxId = ?', [$key])->fetch();
        return $row === false ? null : $row;
    }

    public function recordDebit(string $key, string $subscriber, string $amount, string $currency, array $booking): void
    {
        $this->query(
            "INSERT INTO debits (externalTrxId, subscriberId, amount, currency, referenceId, internalTrxId, timeStamp, statusCode)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'S1000')",
            [$key, $subscriber, $amount, $currency, $booking['referenceId'], $booking['internalTrxId'], $booking['timeStamp']]
        );
    }

    public function recordAttempt(
        string $key, string $subscriber, string $amount, string $currency, ?string $reference, string $code, string $time
    ): void {
        $this->query(
            'INSERT INTO attempts (externalTrxId, subscriberId, amount, currency, referenceId, statusCode, timeStamp)
             VALUES (?, ?, ?, ?, ?, ?, ?)', [$key, $subscriber, $amount, $currency, $reference, $code, $time]
        );
    }

    public function recordSubscription(string $subscriber, string $action, string $state, string $time): string
    {
        $this->query(
            'INSERT INTO subscriptions (subscriberId, action, subscriptionStatus, timeStamp) VALUES (?, ?, ?, ?)',
            [$subscriber, $action, $state, $time]
        );
        return $this->db->lastInsertId();
    }

    public function recordSms(array $subscribers, string $source, string $message, string $time): string
    {
        return $this->transaction(function () use ($subscribers, $source, $message, $time): string {
            foreach ($subscribers as $subscriber) {
                $this->query(
                    'INSERT INTO sms (subscriberId, sourceAddress, message, timeStamp) VALUES (?, ?, ?, ?)',
                    [$subscriber, $source, $message, $time]
                );
            }
            return $this->db->lastInsertId();
        });
    }

    public function journal(?string $subscriber): array
    {
        return $this->transaction(function () use ($subscriber): array {
            $where = $subscriber === null ? '' : ' WHERE subscriberId = ?';
            $args = $subscriber === null ? [] : [$subscriber];
            $result = [];
            foreach (['debits', 'attempts', 'sms', 'subscriptions'] as $table) {
                $result[$table] = $this->query("SELECT * FROM $table$where ORDER BY rowid", $args)->fetchAll();
            }
            return $result;
        });
    }

    private function query(string $sql, array $values): PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($values);
        return $stmt;
    }
}

<?php

declare(strict_types=1);

namespace DailyPass\Repository;

use Doctrine\DBAL\Connection;

final readonly class SubscriberLockRepository
{
    public function __construct(private Connection $db) {}

    // One session owns the lock across several *committed* transactions and the HTTP request.
    public function withSubscriberLock(string $id, callable $work): mixed
    {
        $this->db->fetchOne('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$id]);
        try {
            return $work();
        } finally {
            $this->db->fetchOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$id]);
        }
    }
}

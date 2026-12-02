<?php

declare(strict_types=1);

namespace DailyPass\Database;

use Doctrine\DBAL\Connection;

final readonly class TransactionManager
{
    public function __construct(private Connection $db) {}

    public function run(callable $work): mixed
    {
        return $this->db->transactional($work);
    }
}

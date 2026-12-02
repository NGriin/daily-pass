<?php

declare(strict_types=1);

namespace DailyPass\Database;

use DailyPass\Config\LocalSecrets;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

final class ConnectionFactory
{
    public static function connect(): Connection
    {
        $db = DriverManager::getConnection([
            'driver' => 'pdo_pgsql',
            'host' => getenv('PGHOST') ?: 'db',
            'port' => (int)(getenv('PGPORT') ?: 5432),
            'dbname' => getenv('PGDATABASE') ?: 'daily_pass',
            'user' => getenv('PGUSER') ?: 'daily_pass',
            'password' => LocalSecrets::read('PGPASSWORD', 'db-password'),
        ]);
        $db->executeStatement("SET TIME ZONE 'UTC'");
        return $db;
    }
}

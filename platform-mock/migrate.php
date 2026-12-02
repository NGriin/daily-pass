<?php

declare(strict_types=1);

$db = require __DIR__ . '/database.php';
$db->exec('PRAGMA journal_mode = WAL');
$db->exec('BEGIN IMMEDIATE');
try {
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 0) {
        $db->exec(file_get_contents(__DIR__ . '/migrations/001_create_carrier_ledger.sql'));
        $db->exec('PRAGMA user_version = 1');
    }
    $db->exec('COMMIT');
} catch (Throwable $e) {
    $db->exec('ROLLBACK');
    throw $e;
}

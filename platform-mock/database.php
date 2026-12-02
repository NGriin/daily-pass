<?php

declare(strict_types=1);

$connection = new PDO('sqlite:' . (getenv('MOCK_DB_PATH') ?: '/data/mock.sqlite'), options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$connection->exec('PRAGMA busy_timeout = 10000');
return $connection;

<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;

$container = require dirname(__DIR__).'/bootstrap.php';
$db = $container->get(Connection::class);

function expect(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function startMigration(string $schema): array
{
    $env = getenv();
    $env['PGOPTIONS'] = '-c search_path='.$schema;
    $process = proc_open([PHP_BINARY, dirname(__DIR__).'/bin/console', 'db:migrate'], [
        0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR,
    ], $pipes, env_vars: $env);
    expect(is_resource($process), 'Could not start db:migrate');
    return [$process, $pipes[1]];
}

function finishMigration(array $migration): array
{
    [$process, $output] = $migration;
    $result = stream_get_contents($output);
    fclose($output);
    expect(proc_close($process) === 0, 'db:migrate failed: '.$result);
    return json_decode($result, true, flags: JSON_THROW_ON_ERROR);
}

$schema = 'test_migrations_'.bin2hex(random_bytes(6));
$db->executeStatement('CREATE SCHEMA '.$schema);
try {
    $db->executeStatement('SET search_path TO '.$schema);
    $first = startMigration($schema);
    $second = startMigration($schema);
    $runs = [finishMigration($first), finishMigration($second)];
    expect(in_array([], $runs, true), 'One concurrent runner must find no pending migrations');
    expect((int)$db->fetchOne('SELECT count(*) FROM doctrine_migration_versions') >= 3, 'Versions recorded');
    $db->executeStatement("INSERT INTO subscribers (subscriber_id, state, generation) VALUES ('legacy', 'ACTIVE', 5)");
    $db->executeStatement("INSERT INTO sms_outbox (event_key, subscriber_id, message) VALUES ('pre-upgrade', 'legacy', 'queued')");
    expect(finishMigration(startMigration($schema)) === [], 'Repeat must have no pending migrations');

    // Reproduce a volume from the SQL-file runner, including its durable pending work.
    $db->executeStatement('DROP TABLE doctrine_migration_versions');
    $db->executeStatement('CREATE TABLE migrations (name text PRIMARY KEY)');
    $db->executeStatement("INSERT INTO migrations VALUES ('10-subscriptions.sql'), ('20-billing.sql'), ('30-outbox.sql')");
    finishMigration(startMigration($schema));
    expect($db->fetchOne("SELECT state FROM subscribers WHERE subscriber_id = 'legacy'") === 'ACTIVE', 'Legacy subscriber preserved');
    expect($db->fetchOne("SELECT message FROM sms_outbox WHERE event_key = 'pre-upgrade'") === 'queued', 'Queued message preserved');
    expect(finishMigration(startMigration($schema)) === [], 'Adoption must persist across invocations');
} finally {
    $db->executeStatement('RESET search_path');
    $db->executeStatement('DROP SCHEMA '.$schema.' CASCADE');
}
echo "PASS PostgreSQL migrations, concurrent startup, legacy upgrade and rerun\n";

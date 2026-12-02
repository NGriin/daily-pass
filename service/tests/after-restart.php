<?php
declare(strict_types=1);
use DailyPass\Service\DailyBillingService;
use Doctrine\DBAL\Connection;

$container = require dirname(__DIR__).'/bootstrap.php';
$db = $container->get(Connection::class);
$rows = $db->fetchAllAssociative("SELECT subscriber_id,external_trx_id,reference_id FROM billing_days WHERE status='PAID'");
if (count($rows) < 3) {
    throw new RuntimeException('Missing durable settlements after restart');
}
$active = $db->fetchAssociative("SELECT d.subscriber_id, d.attempt_count, d.external_trx_id
    FROM billing_days d JOIN subscribers s USING (subscriber_id)
    WHERE s.state='ACTIVE' AND d.status='PAID' AND d.billing_day=(now() AT TIME ZONE 'UTC')::date");
if ($active === false) {
    throw new RuntimeException('An ACTIVE paid subscriber is required for the restart test');
}
$run = $container->get(DailyBillingService::class)->run();
if ($run['attempted'] !== 0) {
    throw new RuntimeException('Restarted job dispatched another charge');
}
foreach ($rows as $row) {
    $url = 'http://platform-mock:8080/admin/journal?subscriberId='.rawurlencode($row['subscriber_id']);
    $journal = json_decode(file_get_contents($url), true, flags: JSON_THROW_ON_ERROR);
    $matches = array_values(array_filter($journal['debits'], fn ($d) => $d['externalTrxId'] === $row['external_trx_id']));
    if ($row['external_trx_id'] === $active['external_trx_id']) {
        $actualAttempts = array_filter($journal['attempts'], fn ($a) => $a['externalTrxId'] === $row['external_trx_id']);
        if (count($actualAttempts) !== 1 || (int)$active['attempt_count'] !== 1) {
            throw new RuntimeException('Previously settled active payment was retried');
        }
    }
    if (count($matches) !== 1 || $matches[0]['referenceId'] !== $row['reference_id']) {
        throw new RuntimeException('Mismatch between durable service and operator records');
    }
}
echo "PASS independent journals survived restart\n";

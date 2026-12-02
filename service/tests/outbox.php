<?php
declare(strict_types=1);

use DailyPass\Carrier\CarrierApiClient;
use DailyPass\Repository\SmsOutboxRepository;
use DailyPass\Service\SmsDeliveryService;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

$container = require dirname(__DIR__).'/bootstrap.php';
$db = $container->get(Connection::class);
$messages = $container->get(SmsOutboxRepository::class);
$db->beginTransaction();
try {
    // All fixtures are uncommitted and therefore invisible to the background worker.
    $id = 'mask:'.bin2hex(random_bytes(6));
    $db->insert('subscribers', ['subscriber_id'=>$id, 'state'=>'ACTIVE', 'generation'=>1]);
    $key = 'test-sms-'.$id;
    $messages->enqueue($key, $id, 'Receipt');
    $messages->enqueue($key, $id, 'Receipt');
    $responses = [
        new MockResponse('', ['http_code'=>503]),
        new MockResponse('{"statusCode":"E1337"}'),
    ];
    $mock = new MockHttpClient($responses);
    $outbox = new SmsDeliveryService($messages, new CarrierApiClient($mock, 'http://mock.invalid', 'test-app', 'test-password'));
    $outbox->flush();
    $db->executeStatement('UPDATE sms_outbox SET due_at=now() WHERE event_key=?', [$key]);
    $outbox->flush();
    $db->executeStatement('UPDATE sms_outbox SET due_at=now() WHERE event_key=?', [$key]);
    $outbox->flush();
    $item = $db->fetchAssociative('SELECT attempts, failed_at, sent_at FROM sms_outbox WHERE event_key=?', [$key]);
    if ((int)$item['attempts'] !== 2 || $item['failed_at'] === null || $item['sent_at'] !== null) {
        throw new RuntimeException('Unexpected delivery state after temporary failure then terminal duplicate');
    }
} finally {
    $db->rollBack();
}
if ($db->fetchOne('SELECT 1 FROM sms_outbox WHERE event_key=?', [$key]) !== false) {
    throw new RuntimeException('Rolled-back receipt escaped transaction');
}
echo "PASS transactional SMS enqueue, backoff and terminal delivery failure\n";

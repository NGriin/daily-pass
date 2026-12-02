<?php
declare(strict_types=1);

use DailyPass\Config\CarrierApplicationId;
use DailyPass\Repository\SubscriberLockRepository;
use DailyPass\Request\IncomingSmsRequest;
use DailyPass\Service\DailyBillingService;
use DailyPass\Service\SubscriptionService;
use Doctrine\DBAL\Connection;

$container = require dirname(__DIR__).'/bootstrap.php';
$db = $container->get(Connection::class);
if (getenv('AUTO_RETRIES') !== '0') {
    throw new RuntimeException('Run this suite using tests/run in its own Compose project');
}

function expect(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function api(string $url, ?array $payload = null, int $expected = 200): array
{
    $context = stream_context_create(['http' => [
        'method' => $payload === null ? 'GET' : 'POST',
        'header' => "Content-Type: application/json\r\nConnection: close",
        'content' => $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
        'ignore_errors' => true, 'timeout' => 12,
    ]]);
    $raw = file_get_contents($url, false, $context);
    expect($raw !== false && preg_match('/^HTTP\/\S+ (\d+)/', $http_response_header[0] ?? '', $m) && (int)$m[1] === $expected, 'HTTP status mismatch for '.$url);
    return json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
}

const APP = 'http://service:8080';
const MOCK = 'http://platform-mock:8080';
function newSubscriber(): string
{
    $id = 'tel:'.random_int(1000000000, 9999999999);
    expect(api(APP.'/subscriptions', ['msisdn' => $id])['state'] === 'ACTIVE', 'Activation');
    return $id;
}
function stop(string $id): void
{
    expect(api(MOCK.'/admin/mo', ['sourceAddress' => $id, 'message' => 'STOP'])['statusCode'] === 'S1000', 'STOP ack');
}
function config(string $id, array $codes, array $options = []): void
{
    api(MOCK.'/admin/config', ['subscriberId' => $id, 'codes' => $codes] + $options);
}
function journal(string $id): array
{
    return api(MOCK.'/admin/journal?subscriberId='.rawurlencode($id));
}
function payment(string $id): array
{
    return api(APP.'/charges?subscriberId='.rawurlencode($id))['charges'][0];
}
function startJob(): mixed
{
    $proc = proc_open([PHP_BINARY, dirname(__DIR__).'/bin/console', 'billing:run'], [
        0 => ['file','/dev/null','r'], 1 => ['file','/dev/null','w'], 2 => STDERR,
    ], $pipes);
    expect(is_resource($proc), 'Could not start billing job');
    return $proc;
}
function finish(mixed $proc): void
{
    expect(proc_close($proc) === 0, 'Billing process failed');
}
function runJob(): void { finish(startJob()); }
function until(callable $condition, string $message): void
{
    $end = microtime(true) + 10;
    do {
        if ($condition()) {
            return;
        }
        usleep(20000);
    } while (microtime(true) < $end);
    throw new RuntimeException($message);
}
function makeDue(Connection $db, string $id): void
{
    $db->executeStatement("UPDATE billing_days SET next_attempt_at=now() WHERE subscriber_id=? AND status='RETRY'", [$id]);
}

expect(api(APP.'/health') === ['ready' => true], 'Readiness endpoint');
expect(api(APP.'/status?subscriberId=missing', expected: 404) === ['error' => 'Subscriber not found'], 'Unknown subscription');
api(APP.'/subscriptions', ['msisdn' => '123'], 400);
api(APP.'/subscriptions', ['msisdn' => 'tel:123', 'subscriberId' => 'other'], 400);
api(APP.'/subscriptions', ['subscriberId' => 'tel:invalid'], 400);
api(APP.'/webhooks/mo', ['message' => 'STOP', 'sourceAddress' => 'tel:1'], 400);
$id = newSubscriber();
$status = api(APP.'/status?subscriberId='.$id);
expect($status === [
    'subscriber_id' => $id, 'state' => 'ACTIVE', 'generation' => 1,
    'carrier_action' => null, 'carrier_attempts' => 1, 'last_carrier_code' => 'S1000', 'next_retry_at' => null,
], 'Subscription status must preserve the public fields and their JSON types');
api(APP.'/subscriptions', ['msisdn' => $id]);
$jobs = [startJob(), startJob()];
foreach ($jobs as $job) { finish($job); }
runJob();
$paid = payment($id);
expect($paid['status'] === 'PAID' && $paid['attempt_count'] === 1, 'Parallel and sequential reruns must converge');
$ledger = journal($id);
expect(count($ledger['debits']) === 1 && count($ledger['attempts']) === 1, 'One carrier debit');
expect($paid['reference_id'] === $ledger['debits'][0]['referenceId'], 'Finance and carrier reference must agree');
until(fn () => count(journal($id)['sms']) >= 2, 'Welcome and receipt missing');
$sms = array_column(journal($id)['sms'], 'message');
expect(count($sms) === 2 && str_contains($sms[1], $paid['reference_id']), 'Exactly one welcome and matching receipt on normal delivery');
expect(count($ledger['subscriptions']) === 1, 'Repeated opt-in contacted platform twice');
stop($id);
until(fn () => count(journal($id)['sms']) >= 3, 'Goodbye SMS missing');
expect(str_contains(journal($id)['sms'][2]['message'], 'Goodbye'), 'Goodbye SMS text');
api(APP.'/subscriptions', ['msisdn' => $id]);
runJob();
expect(count(journal($id)['debits']) === 1, 'Reconsent reused the same billing day');
stop($id);
echo "PASS concurrent jobs, receipt, STOP and reconsent\n";

$id = 'mask:Case+Opaque*'.bin2hex(random_bytes(5));
$event = ['subscriberId' => $id, 'status' => 'REGISTERED', 'timeStamp' => gmdate(DATE_ATOM)];
api(MOCK.'/admin/notify', $event);
api(MOCK.'/admin/notify', $event);
expect(count(journal($id)['debits']) === 0, 'Registration callback must not charge');
runJob();
api(MOCK.'/admin/notify', $event);
runJob();
stop($id);
api(MOCK.'/admin/notify', $event);
runJob();
expect(count(journal($id)['debits']) === 1 && api(APP.'/status?subscriberId='.rawurlencode($id))['state'] === 'INACTIVE', 'Alias or stale callback changed outcome');
expect(api(APP.'/subscriptions', ['subscriberId'=>$id])['state'] === 'ACTIVE', 'Masked subscriber must be able to give fresh consent');
runJob();
stop($id);
expect(count(journal($id)['debits']) === 1, 'Alias reconsent duplicated a daily debit');
echo "PASS opaque alias and callback redelivery across STOP\n";

$id = newSubscriber();
config($id, ['E1326','S1000']);
runJob();
runJob();
expect(payment($id)['status'] === 'RETRY' && journal($id)['debits'] === [] && count(journal($id)['attempts']) === 1, 'Grace and due-time gate');
makeDue($db, $id);
runJob();
$attempts = journal($id)['attempts'];
expect(array_column($attempts,'statusCode') === ['E1326','S1000'] && count(array_unique(array_column($attempts,'externalTrxId'))) === 1, 'Top-up must reuse payment key');
stop($id);
$id = newSubscriber();
config($id, ['E1326','E1326','E1326','S1000']);
for ($i=0; $i<4; ++$i) { makeDue($db,$id); runJob(); }
expect(payment($id)['status'] === 'EXHAUSTED' && count(journal($id)['attempts']) === 3 && journal($id)['debits'] === [], 'Enforce retry budget');
stop($id);
$id = newSubscriber();
config($id, ['E1318','S1000']);
$later = 'zz-throttle-'.bin2hex(random_bytes(5));
api(MOCK.'/admin/notify', ['subscriberId'=>$later,'status'=>'REGISTERED']);
runJob();
makeDue($db, $id);
runJob();
expect(count(journal($id)['attempts']) === 1, 'Global throttle bypassed');
expect(journal($later)['attempts'] === [], 'Batch ignored carrier cooldown');
$db->executeStatement('UPDATE billing_throttle SET until_at=now()');
$container->get(DailyBillingService::class)->retryDue();
expect(payment($id)['status'] === 'PAID' && payment($later)['status'] === 'PAID', 'Worker failed to finish a throttled batch');
stop($later);
stop($id);
$id = newSubscriber();
config($id, ['E1308','S1000']);
runJob();
runJob();
expect(api(APP.'/status?subscriberId='.$id)['state'] === 'SUSPENDED' && count(journal($id)['attempts']) === 1, 'Permanent decline retried');
stop($id);
echo "PASS transient, throttle, permanent, bounded retries\n";

$id = newSubscriber();
config($id, ['S1000'], ['loseResponse' => true]);
runJob();
expect(journal($id)['attempts'][0]['statusCode'] === 'S1000' && payment($id)['attempts'][0]['status_code'] === 'UNKNOWN', 'Lost reply must remain uncertain');
makeDue($db,$id);
runJob();
runJob();
expect(payment($id)['status'] === 'REVIEW' && count(journal($id)['debits']) === 1 && count(journal($id)['attempts']) === 2, 'Duplicate after lost reply');
stop($id);

$id = newSubscriber();
config($id, ['S1000'], ['delayMs' => 2400]);
$crashed = startJob();
until(fn () => count(journal($id)['debits']) === 1, 'Carrier never booked the in-flight debit');
expect(proc_terminate($crashed, 9), 'Could not terminate charging process');
proc_close($crashed);
config($id, []);
makeDue($db,$id);
runJob();
$payment = payment($id);
expect($payment['status'] === 'REVIEW' && $payment['attempts'][0]['finished_at'] === null && count(journal($id)['debits']) === 1, 'Crash recovery double-charged or invented acknowledgement');
stop($id);
echo "PASS lost reply and SIGKILL after carrier settlement\n";

$id = newSubscriber();
$waiting = $container->get(SubscriberLockRepository::class)->withSubscriberLock($id, function () use ($container, $db, $id) {
    $job = startJob();
    // Observe the specific contender in PostgreSQL. It has already selected our subscriber.
    until(fn () => (bool)$db->fetchOne(<<<'SQL'
        SELECT 1 FROM pg_locks owner JOIN pg_locks waiting
          USING(locktype, database, classid, objid, objsubid)
        WHERE owner.pid=pg_backend_pid() AND owner.locktype='advisory'
          AND owner.granted AND NOT waiting.granted
        SQL), 'Billing did not reach the shared lock');
    // Advisory locks are reentrant on this session. Commit the actual MO handler first.
    $applicationId = $container->get(CarrierApplicationId::class);
    $container->get(SubscriptionService::class)->receiveSms(IncomingSmsRequest::fromPayload(
        ['applicationId' => $applicationId->value, 'sourceAddress' => $id, 'message' => 'STOP'], $applicationId
    ));
    return $job;
});
finish($waiting);
expect(journal($id)['attempts'] === [], 'Preselected job dispatched a debit after STOP');
$id = newSubscriber();
config($id, ['S1000'], ['delayMs' => 1000]);
$first = startJob();
until(fn () => count(journal($id)['debits']) === 1, 'Debit has not reached operator');
stop($id);
finish($first);
runJob();
expect(count(journal($id)['attempts']) === 1 && payment($id)['status'] === 'PAID', 'Already dispatched debit lost or repeated after STOP');
echo "PASS both orders of the STOP race\n";


$id = newSubscriber();
$yesterday = $db->fetchOne("SELECT (now() AT TIME ZONE 'UTC')::date - 1");
$oldKey = hash('sha256', "daily-pass/v1\0".$id."\0".$yesterday);
$db->executeStatement("INSERT INTO billing_days
    (subscriber_id,billing_day,generation,external_trx_id,amount,currency,status,attempt_count,next_attempt_at)
    VALUES (?,?,1,?,'5.00','XTS','RETRY',1,now())", [$id,$yesterday,$oldKey]);
$db->executeStatement("INSERT INTO billing_attempts
    (external_trx_id,attempt_no,finished_at,status_code) VALUES (?,1,now(),'E1326')", [$oldKey]);
$container->get(DailyBillingService::class)->retryDue();
expect(journal($id)['debits'] === [], 'Yesterday’s grace escaped the day boundary');
runJob();
$history = api(APP.'/charges?subscriberId='.$id)['charges'];
expect(count($history) === 2 && $history[0]['status'] === 'PAID' && $history[1]['status'] === 'EXHAUSTED', 'UTC day rollover history');
expect($history[0]['external_trx_id'] !== $oldKey && count(journal($id)['debits']) === 1, 'New day must have its own debit');
// Leave this successfully charged subscriber ACTIVE for the full container restart test.
echo "PASS UTC billing day rollover\n";

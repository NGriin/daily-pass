<?php

declare(strict_types=1);

use DailyPass\Carrier\CarrierApiClient;
use DailyPass\Config\CarrierApplicationId;
use DailyPass\Database\TransactionManager;
use DailyPass\Repository\SmsOutboxRepository;
use DailyPass\Repository\SubscriberLockRepository;
use DailyPass\Repository\SubscriptionRepository;
use DailyPass\Request\IncomingSmsRequest;
use DailyPass\Request\SubscriptionNotificationRequest;
use DailyPass\Service\SubscriptionService;
use Doctrine\DBAL\Connection;

$container = require __DIR__ . '/../bootstrap.php';
$subscriptions = $container->get(SubscriptionService::class);
$db = $container->get(Connection::class);
$appId = $container->get(CarrierApplicationId::class);
$id = 'tel:77' . random_int(10000000, 99999999);
$alias = 'masked-' . bin2hex(random_bytes(6));

function expectSame(mixed $expected, mixed $actual, string $reason): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($reason . ' (received ' . json_encode($actual) . ')');
    }
}

$notify = static function (string $subscriber, string $status, string $when) use ($appId, $subscriptions): void {
    $result = $subscriptions->receiveNotification(SubscriptionNotificationRequest::fromPayload([
        'applicationId' => $appId->value, 'subscriberId' => $subscriber, 'status' => $status,
        'timeStamp' => $when, 'version' => '1.0', 'frequency' => 'DAILY',
    ], $appId));
    expectSame('S1000', $result['statusCode'], 'Carrier notification must be acknowledged');
};
$stop = static function (string $subscriber) use ($appId, $subscriptions): void {
    $result = $subscriptions->receiveSms(IncomingSmsRequest::fromPayload([
        'applicationId' => $appId->value, 'sourceAddress' => $subscriber,
        'version' => '1.0', 'encoding' => '0', 'message' => ' stop ',
    ], $appId));
    expectSame('S1000', $result['statusCode'], 'STOP must be acknowledged');
};

// An externally registered masked alias works end-to-end. Replaying a callback after a
// permanent billing failure must never silently lift that suspension.
$notify($alias, 'REGISTERED', '2020-01-02T00:00:00Z');
$state = $subscriptions->status($alias);
expectSame('ACTIVE', $state->state, 'First carrier registration grants access');
$db->update('subscribers', ['state' => 'SUSPENDED'], ['subscriber_id' => $alias]);
$notify($alias, 'REGISTERED', '2020-01-02T00:00:00Z');
$notify($alias, 'REGISTERED', '2020-01-03T00:00:00Z');
expectSame('SUSPENDED', $subscriptions->status($alias)->state, 'Registration cannot undo suspension');
$stop($alias);
$stop($alias);
$notify($alias, 'REGISTERED', '2030-01-01T00:00:00Z');
expectSame('INACTIVE', $subscriptions->status($alias)->state, 'Even a delayed registration after STOP cannot reactivate');

$initial = $subscriptions->optIn($id);
expectSame('ACTIVE', $initial->state, 'Confirmed opt-in activates');
$repeated = $subscriptions->optIn($id);
expectSame($initial->generation, $repeated->generation, 'Repeated opt-in must keep the original consent');
$unregisteredAt = (new DateTimeImmutable('+1 second'))->format(DATE_ATOM);
$notify($id, 'UNREGISTERED', $unregisteredAt);
expectSame('INACTIVE', $subscriptions->status($id)->state, 'UNREGISTERED revokes current consent');
$newConsent = $subscriptions->optIn($id);
expectSame((int) $initial->generation + 1, (int) $newConsent->generation, 'Re-subscription creates a new consent');
$notify($id, 'UNREGISTERED', $unregisteredAt);
$notify($id, 'UNREGISTERED', '2020-01-01T00:00:00Z');
expectSame('ACTIVE', $subscriptions->status($id)->state, 'Replayed or older unregistration must not cancel newer consent');
$stop($id);
echo "Subscription lifecycle tests passed\n";

// A remote outage must not delay the local revocation; recovery can finish unsubscribing.
$outage = new Symfony\Component\HttpClient\MockHttpClient(
    fn () => new Symfony\Component\HttpClient\Response\MockResponse('', ['http_code' => 503])
);
$offline = new SubscriptionService(
    $container->get(SubscriptionRepository::class),
    $container->get(SubscriberLockRepository::class),
    $container->get(SmsOutboxRepository::class),
    new CarrierApiClient($outage, 'http://mock.invalid', $appId->value, 'test-password'),
    $container->get(TransactionManager::class),
);
$subscriber = 'tel:78'.random_int(10000000, 99999999);
$subscriptions->optIn($subscriber);
$offline->receiveSms(IncomingSmsRequest::fromPayload(['applicationId'=>$appId->value, 'sourceAddress'=>$subscriber, 'message'=>'STOP'], $appId));
$state = $subscriptions->status($subscriber);
expectSame('INACTIVE', $state->state, 'Outage must not undo local STOP');
expectSame('0', $state->carrierAction, 'Remote opt-out must remain pending');
$db->executeStatement('UPDATE subscribers SET next_retry_at=now() WHERE subscriber_id=?', [$subscriber]);
$subscriptions->recover();
expectSame(null, $subscriptions->status($subscriber)->carrierAction, 'Recovered opt-out');
echo "PASS STOP with carrier unavailable and durable recovery\n";

// Redeliver an old, already-consumed callback with an operator clock ahead of ours.
// The event inbox must suppress it even during a new pending consent generation.
$future = (new DateTimeImmutable('+2 hours'))->format(DATE_ATOM);
$notify($subscriber, 'REGISTERED', $future);
$pending = $offline->optIn($subscriber);
expectSame('PENDING', $pending->state, 'Offline opt-in must wait for confirmation');
$notify($subscriber, 'REGISTERED', $future);
expectSame('PENDING', $subscriptions->status($subscriber)->state, 'Old duplicate incorrectly confirmed new generation');
$stop($subscriber);
echo "PASS old REGISTERED replay during a new pending consent\n";

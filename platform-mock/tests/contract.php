<?php

declare(strict_types=1);

function request(string $path, ?array $payload = null): array
{
    $context = stream_context_create(['http' => [
        'method' => $payload === null ? 'GET' : 'POST',
        'header' => "Content-Type: application/json\r\nConnection: close",
        'content' => $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR),
        'ignore_errors' => true,
        'timeout' => 5,
    ]]);
    $body = file_get_contents('http://127.0.0.1:8080' . $path, false, $context);
    if ($body === false || !preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $match)) {
        throw new RuntimeException("No HTTP response from $path");
    }
    return [(int) $match[1], json_decode($body, true, flags: JSON_THROW_ON_ERROR)];
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function secret(string $variable, string $file): string
{
    return getenv($variable) ?: trim(file_get_contents('/run/daily-pass/' . $file));
}

$auth = [
    'applicationId' => secret('CARRIER_APP_ID', 'app-id'),
    'password' => secret('CARRIER_PASSWORD', 'password'),
];
$id = 'mask:' . bin2hex(random_bytes(6));
$key = bin2hex(random_bytes(16));
$debit = $auth + [
    'externalTrxId' => $key, 'subscriberId' => $id,
    'paymentInstrumentName' => 'Mobile Account', 'currency' => 'XTS', 'amount' => '5.00',
];
$charge = '/caas/direct/debit';
$filter = '/admin/journal?subscriberId=' . rawurlencode($id);

[$status] = request($charge, ['password' => bin2hex(random_bytes(12))] + $debit);
expect($status === 401, 'Invalid credentials must fail');
[$status] = request($charge, ['amount' => '5.0'] + $debit);
expect($status === 400, 'A non-canonical amount must fail');
[$status] = request($charge, ['subscriberId' => 'tel:bad'] + $debit);
expect($status === 400, 'A malformed telephone address must fail');

[$status] = request('/admin/config', [
    'subscriberId' => $id, 'codes' => ['E1326', 'E1318', 'S1000'], 'loseResponse' => true,
]);
expect($status === 200, 'Fixture configuration failed');
foreach (['E1326', 'E1318'] as $code) {
    [$status, $result] = request($charge, $debit);
    expect($status === 200 && $result['statusCode'] === $code, 'Retryable decline should preserve the key');
}
[$status] = request($charge, $debit);
expect($status === 503, 'Booked debit should simulate a lost response');
[$status, $duplicate] = request($charge, $debit);
expect($status === 200 && $duplicate['statusCode'] === 'E1337', 'Replayed debit should be terminal duplicate');
[, $journal] = request($filter);
expect(count($journal['debits']) === 1, 'Only one settlement allowed');
$booked = $journal['debits'][0];
expect($booked['amount'] === '5.00' && $booked['externalTrxId'] === $key, 'Charge journal fields incorrect');
expect($booked['referenceId'] !== '' && $booked['referenceId'] === $duplicate['referenceId'], 'Original reference missing');
expect(array_column($journal['attempts'], 'statusCode') === ['E1326', 'E1318', 'S1000', 'E1337'], 'Attempt trail incorrect');
expect(!str_contains(json_encode($journal, JSON_THROW_ON_ERROR), $auth['password']), 'Journal leaked credentials');

request('/admin/config', ['subscriberId' => $id, 'codes' => ['E1308', 'E1337']]);
foreach (['E1308', 'E1337'] as $code) {
    [$status, $result] = request($charge, ['externalTrxId' => bin2hex(random_bytes(16))] + $debit);
    expect($status === 200 && $result['statusCode'] === $code && !isset($result['referenceId']), 'Unbooked decline claimed a settlement');
}
[, $journal] = request($filter);
expect(count($journal['debits']) === 1, 'Declines must never create a debit');

foreach (['1' => 'REGISTERED', '0' => 'UNREGISTERED'] as $action => $wanted) {
    [$status, $response] = request('/subscription/send', $auth + [
        'subscriberId' => $id, 'version' => '1.0', 'action' => (string) $action,
    ]);
    expect($status === 200 && $response['subscriptionStatus'] === $wanted, 'Opt-in/out contract failed');
}
[$status] = request('/sms/send', $auth + [
    'version' => '1.0', 'sourceAddress' => '4040', 'destinationAddresses' => [$id],
    'encoding' => '0', 'message' => 'Contract test receipt',
]);
expect($status === 200, 'SMS submission failed');
[, $journal] = request($filter);
expect(array_column($journal['subscriptions'], 'action') === ['1', '0'], 'Subscription trail incorrect');
expect(array_column($journal['sms'], 'message') === ['Contract test receipt'], 'SMS missing from journal');

echo "Mock contract passed (declines, lost response, replay, journals, auth, opt-in/out, SMS).\n";

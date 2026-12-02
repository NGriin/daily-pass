<?php

declare(strict_types=1);

require dirname(__DIR__) . '/CarrierLedgerRepository.php';
require dirname(__DIR__) . '/CarrierSimulator.php';

function field(array $body, string $name, int $max = 256): string
{
    $value = $body[$name] ?? null;
    if (!is_string($value) || trim($value) === '' || strlen($value) > $max) {
        throw new RequestError("Invalid $name", 400);
    }
    return $value;
}

function address(mixed $value): string
{
    if (!is_string($value) || !preg_match('/\A[\x21-\x7e]{1,128}\z/', $value)
        || (str_starts_with($value, 'tel:') && !preg_match('/\Atel:[0-9]{1,64}\z/', $value))) {
        throw new RequestError('Invalid subscriber address', 400);
    }
    return $value;
}

function body(): array
{
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        throw new RequestError('Expected application/json', 415);
    }
    $raw = file_get_contents('php://input', length: 65537);
    if (strlen($raw) > 65536) {
        throw new RequestError('Request body too large', 413);
    }
    try {
        $object = json_decode($raw, depth: 32, flags: JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RequestError('Invalid JSON', 400);
    }
    if (!$object instanceof stdClass) {
        throw new RequestError('Expected a JSON object', 400);
    }
    return get_object_vars($object);
}

function credential(string $variable, string $file): string
{
    $value = getenv($variable);
    if ($value === false || $value === '') {
        $value = trim((string) @file_get_contents('/run/daily-pass/' . $file));
    }
    if ($value === '') {
        throw new RuntimeException('Missing carrier configuration');
    }
    return $value;
}

function authenticate(array $data): void
{
    $app = credential('CARRIER_APP_ID', 'app-id');
    $password = credential('CARRIER_PASSWORD', 'password');
    if (!is_string($data['applicationId'] ?? null) || !is_string($data['password'] ?? null)
        || !hash_equals($app, $data['applicationId']) || !hash_equals($password, $data['password'])) {
        throw new RequestError('Invalid credentials', 401);
    }
}

function callback(string $path, array $data): array
{
    $base = rtrim(getenv('SERVICE_URL') ?: 'http://service:8080', '/');
    $data['applicationId'] = credential('CARRIER_APP_ID', 'app-id');
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json\r\nConnection: close",
        'content' => json_encode($data, JSON_THROW_ON_ERROR), 'timeout' => 15,
        'follow_location' => 0, 'ignore_errors' => true,
    ]]);
    $response = @file_get_contents($base . $path, false, $context, length: 65536);
    if ($response === false || !preg_match('/^HTTP\/\S+ 2[0-9]{2}\b/', $http_response_header[0] ?? '')
        || (json_decode($response, true)['statusCode'] ?? null) !== 'S1000') {
        throw new RequestError('Service did not acknowledge the callback', 502);
    }
    return ['statusCode' => 'S1000', 'statusDetail' => 'Success'];
}

function handle(CarrierSimulator $carrier, CarrierLedgerRepository $ledger): array
{
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $success = ['statusCode' => 'S1000', 'statusDetail' => 'Success'];
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        return match ($path) {
            '/health' => $success,
            '/admin/journal' => $success + $ledger->journal(isset($_GET['subscriberId']) ? address($_GET['subscriberId']) : null),
            default => throw new RequestError('Route not found', 404),
        };
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new RequestError('Method not allowed', 405);
    }
    $data = body();
    switch ($path) {
        case '/admin/config':
            $codes = $data['codes'] ?? null;
            $lose = $data['loseResponse'] ?? false;
            $delay = $data['delayMs'] ?? 0;
            if (!is_array($codes) || !array_is_list($codes) || count($codes) > 256
                || !is_bool($lose) || !is_int($delay) || $delay < 0 || $delay > 30000) {
                throw new RequestError('Invalid charge configuration', 400);
            }
            foreach ($codes as $code) {
                if (!is_string($code) || !isset(CarrierSimulator::CODES[$code])) {
                    throw new RequestError('Unknown charge code', 400);
                }
            }
            $ledger->configureDebits(address($data['subscriberId'] ?? null), $codes, $lose, $delay);
            return $success;
        case '/admin/notify':
            $state = field($data, 'status');
            if (!in_array($state, ['REGISTERED', 'UNREGISTERED', 'PENDING', 'CHARGE'], true)) {
                throw new RequestError('Unknown subscription status', 400);
            }
            return callback('/webhooks/subscription', [
                'subscriberId' => address($data['subscriberId'] ?? null),
                'status' => $state, 'version' => '1.0', 'frequency' => 'DAILY',
                'timeStamp' => array_key_exists('timeStamp', $data) ? field($data, 'timeStamp', 64) : timestamp(),
            ]);
        case '/admin/mo':
            return callback('/webhooks/mo', [
                'sourceAddress' => address($data['sourceAddress'] ?? null),
                'message' => field($data, 'message', 4096), 'version' => '1.0', 'encoding' => '0',
            ]);
        case '/subscription/send':
            authenticate($data);
            if (($data['version'] ?? null) !== '1.0' || !in_array($data['action'] ?? null, ['1', '0'], true)) {
                throw new RequestError('Invalid subscription request', 400);
            }
            return $success + $carrier->subscription(address($data['subscriberId'] ?? null), $data['action']);
        case '/sms/send':
            authenticate($data);
            $destinations = $data['destinationAddresses'] ?? null;
            if (($data['version'] ?? null) !== '1.0' || ($data['encoding'] ?? null) !== '0'
                || !$destinations || !is_array($destinations) || !array_is_list($destinations)) {
                throw new RequestError('Invalid SMS request', 400);
            }
            return $success + $carrier->sms(
                array_map('address', $destinations), field($data, 'sourceAddress'), field($data, 'message', 4096)
            );
        case '/caas/direct/debit':
            authenticate($data);
            $amount = field($data, 'amount');
            if (!preg_match('/\A(?:0|[1-9][0-9]{0,9})\.[0-9]{2}\z/', $amount) || $amount === '0.00'
                || ($data['currency'] ?? null) !== 'XTS' || ($data['paymentInstrumentName'] ?? null) !== 'Mobile Account') {
                throw new RequestError('Invalid debit amount, currency or instrument', 400);
            }
            return $carrier->charge(field($data, 'externalTrxId'), address($data['subscriberId'] ?? null), $amount, 'XTS');
        default:
            throw new RequestError('Route not found', 404);
    }
}

try {
    $ledger = new CarrierLedgerRepository(require dirname(__DIR__) . '/database.php');
    $response = handle(new CarrierSimulator($ledger), $ledger);
} catch (RequestError $e) {
    http_response_code($e->getCode());
    $response = ['statusCode' => 'HTTP' . $e->getCode(), 'statusDetail' => $e->getMessage()];
} catch (Throwable) {
    http_response_code(500);
    $response = ['statusCode' => 'HTTP500', 'statusDetail' => 'Internal mock error'];
}
header('Content-Type: application/json');
echo json_encode($response, JSON_THROW_ON_ERROR);

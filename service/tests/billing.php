<?php

declare(strict_types=1);

use DailyPass\Billing\CarrierDebitDecision;

require_once dirname(__DIR__).'/src/Billing/CarrierDebitDecision.php';

// The key is opaque. Only the matching success response can authorize a receipt.
$key = 'expected-key';
$success = ['statusCode' => 'S1000', 'externalTrxId' => $key, 'referenceId' => 'carrier-01'];
$cases = [
    [$success, 1, 'PAID', 'S1000', 'carrier-01'],
    [array_replace($success, ['externalTrxId' => 'someone-else']), 1, 'REVIEW', 'S1000', null],
    [array_diff_key($success, ['externalTrxId' => true]), 1, 'REVIEW', 'S1000', null],
    [array_replace($success, ['referenceId' => ' ']), 1, 'REVIEW', 'S1000', null],
    [['statusCode' => 'E1326'], 1, 'RETRY', 'E1326', null],
    [['statusCode' => 'E1326'], 3, 'EXHAUSTED', 'E1326', null],
    [['statusCode' => 'E1318'], 2, 'RETRY', 'E1318', null],
    [['statusCode' => 'E1318'], 3, 'EXHAUSTED', 'E1318', null],
    [['statusCode' => 'E1308'], 1, 'SUSPENDED', 'E1308', null],
    [['statusCode' => 'E1308', 'externalTrxId' => 'wrong'], 1, 'REVIEW', 'E1308', null],
    [['statusCode' => 'E1337'], 1, 'REVIEW', 'E1337', null],
    [['statusCode' => 'E1337', 'externalTrxId' => $key, 'referenceId' => 'dup-ref'], 1, 'REVIEW', 'E1337', 'dup-ref'],
    [['statusCode' => 'E9000'], 1, 'REVIEW', 'E9000', null],
    [null, 1, 'RETRY', 'UNKNOWN', null],
    [null, 3, 'REVIEW', 'UNKNOWN', null],
];

foreach ($cases as [$response, $attempt, $state, $code, $reference]) {
    $decision = CarrierDebitDecision::classify($key, $response, $attempt);
    if ([$decision->state, $decision->code, $decision->reference] !== [$state, $code, $reference]) {
        throw new RuntimeException("Unexpected decision for $code, attempt $attempt");
    }
}
echo "Debit decision tests passed.\n";

<?php
declare(strict_types=1);

use DailyPass\Validation\BillingAmount;
use DailyPass\Validation\SubscriberIdentifier;

require dirname(__DIR__).'/vendor/autoload.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

foreach (['5.00', '0.01', '1000000000.99'] as $fee) {
    check(BillingAmount::validate($fee) === $fee, 'valid fee');
}
foreach (['0.00', '01.00', '1', '1.0', '1e0', '1.000', '-1.00', "5.00\n"] as $fee) {
    try {
        BillingAmount::validate($fee);
    } catch (InvalidArgumentException) {
        continue;
    }
    throw new RuntimeException('Invalid fee accepted');
}
check(SubscriberIdentifier::fromValue('alias:aB+42=*') === 'alias:aB+42=*', 'preserve alias');
check(SubscriberIdentifier::fromPhone('tel:00001') === 'tel:00001', 'preserve leading zeros');
foreach (['', "tel:123\n", 'tel:xx', "a\0b", ['masked'], str_repeat('x', 129)] as $id) {
    try {
        SubscriberIdentifier::fromValue($id);
    } catch (InvalidArgumentException) {
        continue;
    }
    throw new RuntimeException('Invalid subscriber accepted');
}
echo "PASS fee and identifier boundaries\n";

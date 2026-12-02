<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
$secrets = [
    DailyPass\Config\LocalSecrets::read('CARRIER_APP_ID','app-id'),
    DailyPass\Config\LocalSecrets::read('CARRIER_PASSWORD','password'),
];
$lines = 0;
while (($line = fgets(STDIN)) !== false) {
    ++$lines;
    foreach ($secrets as $secret) {
        if (str_contains($line, $secret)) {
            throw new RuntimeException('Carrier credential appeared in container logs');
        }
    }
}
if ($lines === 0) {
    throw new RuntimeException('No logs to verify');
}
echo "PASS generated credentials absent from logs\n";

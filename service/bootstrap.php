<?php

declare(strict_types=1);

use DailyPass\Kernel;

require_once __DIR__.'/vendor/autoload.php';

$kernel = new Kernel('prod', false);
$kernel->boot();
return $kernel->getContainer();

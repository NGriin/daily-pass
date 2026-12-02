<?php

declare(strict_types=1);

namespace DailyPass\Config;

use RuntimeException;

final class LocalSecrets
{
    public static function read(string $variable, string $file): string
    {
        $value = getenv($variable);
        if ($value === false || $value === '') {
            $value = trim((string)@file_get_contents('/run/daily-pass/'.$file));
        }
        if ($value === '') {
            throw new RuntimeException('Missing local credentials');
        }
        return $value;
    }
}

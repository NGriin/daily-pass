<?php

declare(strict_types=1);

namespace DailyPass\Entity;

final readonly class OutboxMessage
{
    public function __construct(
        public int $id,
        public string $subscriberId,
        public string $text,
        public int $attempts,
    ) {}
}

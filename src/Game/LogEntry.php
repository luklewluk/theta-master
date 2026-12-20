<?php

namespace App\Game;

final readonly class LogEntry
{
    public function __construct(
        public int $day,
        public string $date,
        /** trade, exercise, assignment, expiration, margin, news, info */
        public string $category,
        public string $message,
    ) {
    }
}

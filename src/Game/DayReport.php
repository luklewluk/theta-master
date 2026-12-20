<?php

namespace App\Game;

/**
 * What happened since the player last acted: shown after advancing.
 */
final readonly class DayReport
{
    /**
     * @param list<LogEntry> $entries
     */
    public function __construct(
        public string $fromDate,
        public string $toDate,
        public int $days,
        public float $spotChange,
        public float $iv30Change,
        public float $netLiqChange,
        public array $entries,
    ) {
    }
}

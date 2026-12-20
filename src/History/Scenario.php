<?php

namespace App\History;

/**
 * The real stock and start day behind a historical game. Kept secret until the game ends.
 */
final readonly class Scenario
{
    public function __construct(
        public string $symbol,
        public string $name,
        /** Index in {@see ScenarioData} of the game's first day. */
        public int $startIndex,
        public string $startDate,
    ) {
    }
}

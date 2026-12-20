<?php

namespace App\History;

/**
 * The real stock and start day behind a historical game. Kept secret until the game ends.
 */
final class Scenario
{
    /**
     * Game prices are the real prices times this. Not a promoted readonly property, so that games saved before it
     * existed load with the default.
     */
    public private(set) float $priceScale = 1.0;

    public function __construct(
        public readonly string $symbol,
        public readonly string $name,
        /** Index in {@see ScenarioData} of the game's first day. */
        public readonly int $startIndex,
        public readonly string $startDate,
        float $priceScale = 1.0,
    ) {
        $this->priceScale = $priceScale;
    }
}

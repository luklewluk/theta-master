<?php

namespace App\Market;

final readonly class DayResult
{
    /**
     * @param list<string> $news what a trader would read about the day
     */
    public function __construct(
        public MarketState $state,
        public DayBar $bar,
        public array $news,
        public bool $earningsDay,
    ) {
    }
}

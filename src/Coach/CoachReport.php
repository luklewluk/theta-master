<?php

namespace App\Coach;

final readonly class CoachReport
{
    /**
     * @param list<Advice> $items the portfolio first, then the trades, then the ideas
     */
    public function __construct(
        public array $items,
    ) {
    }

    public function flag(): Flag
    {
        return Flag::worst(...array_map(static fn (Advice $advice): Flag => $advice->flag, $this->items));
    }

    public function forContract(string $key): ?Advice
    {
        foreach ($this->items as $advice) {
            if (\in_array($key, $advice->contracts, true)) {
                return $advice;
            }
        }

        return null;
    }
}

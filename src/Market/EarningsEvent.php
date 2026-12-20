<?php

namespace App\Market;

final readonly class EarningsEvent
{
    public function __construct(
        /** The move happens at the open of this trading day (results published the evening before). */
        public \DateTimeImmutable $date,
        /** Expected absolute move priced by the options, as a fraction of spot. */
        public float $impliedMove,
    ) {
    }

    /** Variance of the jump whose expected absolute value is the implied move: E|X| = s * sqrt(2 / pi). */
    public function variance(): float
    {
        return ($this->impliedMove * sqrt(M_PI / 2)) ** 2;
    }
}

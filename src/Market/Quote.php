<?php

namespace App\Market;

use App\Pricing\Greeks;
use App\Trading\Contract;

final readonly class Quote
{
    public function __construct(
        public Contract $contract,
        public float $bid,
        public float $ask,
        /** Model price. */
        public float $mid,
        public float $iv,
        public Greeks $greeks,
        public float $intrinsic,
        /** Years to expiry. */
        public float $time,
    ) {
    }

    /** Price paid when buying (positive quantity) or received when selling. */
    public function fillPrice(int $quantity): float
    {
        return $quantity > 0 ? $this->ask : $this->bid;
    }

    public function timeValue(): float
    {
        return max(0.0, $this->mid - $this->intrinsic);
    }
}

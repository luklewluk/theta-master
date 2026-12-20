<?php

namespace App\Trading;

final class Position
{
    public function __construct(
        public readonly Contract $contract,
        /** Signed: shares for the stock, contracts for options. */
        public int $quantity,
        /** Average open price per share. */
        public float $averagePrice,
        public int $openedDay,
    ) {
    }

    public function marketValue(float $price): float
    {
        return $this->quantity * $price * $this->contract->multiplier();
    }

    public function costBasis(): float
    {
        return $this->quantity * $this->averagePrice * $this->contract->multiplier();
    }
}

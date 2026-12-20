<?php

namespace App\Trading;

final readonly class Fill
{
    public function __construct(
        public int $day,
        public \DateTimeImmutable $date,
        public Contract $contract,
        /** Signed: positive bought, negative sold. */
        public int $quantity,
        public float $price,
        public float $commission,
        public FillKind $kind,
        /** P&L realized by the part of the fill that closed a position, before commission. */
        public float $realizedPnl,
        public ?int $orderId,
    ) {
    }

    public function cashFlow(): float
    {
        return -$this->quantity * $this->price * $this->contract->multiplier() - $this->commission;
    }
}

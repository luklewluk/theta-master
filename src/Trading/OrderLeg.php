<?php

namespace App\Trading;

final readonly class OrderLeg
{
    public function __construct(
        public Contract $contract,
        /** Signed: positive buys, negative sells. Shares for the stock, contracts for options. */
        public int $quantity,
    ) {
    }

    /**
     * @return array{contract: string, quantity: int}
     */
    public function toArray(): array
    {
        return ['contract' => $this->contract->key(), 'quantity' => $this->quantity];
    }
}

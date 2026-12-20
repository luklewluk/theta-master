<?php

namespace App\Trading;

final readonly class Commissions
{
    public function __construct(
        public float $perContract,
        public float $perShare,
    ) {
    }

    public function for(Contract $contract, int $quantity): float
    {
        return abs($quantity) * ($contract->isStock() ? $this->perShare : $this->perContract);
    }
}

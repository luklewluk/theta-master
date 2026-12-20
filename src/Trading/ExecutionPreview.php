<?php

namespace App\Trading;

final readonly class ExecutionPreview
{
    /**
     * @param list<array{leg: OrderLeg, price: float, commission: float}> $fills
     */
    public function __construct(
        public array $fills,
        /** Cash received (positive, a credit) or paid (negative, a debit), commissions excluded. */
        public float $netCash,
        public float $commission,
        public float $marginBefore,
        public float $marginAfter,
        public float $netLiquidationAfter,
        public ?string $rejection,
    ) {
    }

    public function accepted(): bool
    {
        return null === $this->rejection;
    }

    public function buyingPowerAfter(): float
    {
        return $this->netLiquidationAfter - $this->marginAfter;
    }
}

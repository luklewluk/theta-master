<?php

namespace App\Trading;

use App\Market\MarketSnapshot;

final class Portfolio
{
    /** @var array<string, Position> */
    public array $positions = [];

    /** @var list<Fill> */
    public array $fills = [];

    public float $realizedPnl = 0.0;
    public float $commissions = 0.0;
    public float $interest = 0.0;
    public float $dividends = 0.0;

    public function __construct(
        public float $cash,
    ) {
    }

    public function __clone()
    {
        foreach ($this->positions as $key => $position) {
            $this->positions[$key] = clone $position;
        }
    }

    public function position(string $key): ?Position
    {
        return $this->positions[$key] ?? null;
    }

    public function quantity(string $key): int
    {
        return $this->positions[$key]->quantity ?? 0;
    }

    /**
     * Strikes of the open positions in an expiry. They stay in the chain when the market no longer lists them.
     *
     * @return list<float>
     */
    public function strikes(\DateTimeImmutable $expiry): array
    {
        $strikes = [];
        foreach ($this->positions as $position) {
            if ($position->contract->expiry?->format('Y-m-d') === $expiry->format('Y-m-d')) {
                $strikes[] = $position->contract->strike;
            }
        }
        sort($strikes);

        return $strikes;
    }

    /**
     * Books a fill: nets it against the open position, realizes P&L on the closed part and moves cash.
     */
    public function apply(Contract $contract, int $quantity, float $price, float $commission, FillKind $kind, int $day, \DateTimeImmutable $date, ?int $orderId = null): Fill
    {
        $key = $contract->key();
        $position = $this->positions[$key] ?? null;
        $realized = 0.0;

        if (null === $position) {
            $this->positions[$key] = new Position($contract, $quantity, $price, $day);
        } elseif (($position->quantity > 0) === ($quantity > 0)) {
            $total = $position->quantity + $quantity;
            $position->averagePrice = ($position->averagePrice * abs($position->quantity) + $price * abs($quantity)) / abs($total);
            $position->quantity = $total;
        } else {
            $closed = min(abs($quantity), abs($position->quantity));
            $sign = $position->quantity > 0 ? 1 : -1;
            $realized = $closed * ($price - $position->averagePrice) * $sign * $contract->multiplier();
            $remaining = $position->quantity + $quantity;
            if (0 === $remaining) {
                unset($this->positions[$key]);
            } elseif (($remaining > 0) === ($position->quantity > 0)) {
                $position->quantity = $remaining;
            } else {
                $this->positions[$key] = new Position($contract, $remaining, $price, $day);
            }
        }

        $fill = new Fill($day, $date, $contract, $quantity, $price, $commission, $kind, $realized, $orderId);
        $this->cash += $fill->cashFlow();
        $this->realizedPnl += $realized;
        $this->commissions += $commission;
        $this->fills[] = $fill;

        return $fill;
    }

    public function netLiquidation(MarketSnapshot $market): float
    {
        return $this->cash + $this->positionsValue($market);
    }

    public function positionsValue(MarketSnapshot $market): float
    {
        $value = 0.0;
        foreach ($this->positions as $position) {
            $value += $position->marketValue($market->value($position->contract));
        }

        return $value;
    }

    /**
     * @return list<Position>
     */
    public function sortedPositions(): array
    {
        $positions = array_values($this->positions);
        usort($positions, static fn (Position $a, Position $b): int => [$a->contract->expiry?->format('Y-m-d') ?? '', $a->contract->strike ?? 0, $a->contract->right?->value ?? '']
            <=> [$b->contract->expiry?->format('Y-m-d') ?? '', $b->contract->strike ?? 0, $b->contract->right?->value ?? '']);

        return $positions;
    }
}

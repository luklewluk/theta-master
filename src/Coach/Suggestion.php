<?php

namespace App\Coach;

use App\Market\MarketSnapshot;
use App\Trading\OrderLeg;

final readonly class Suggestion
{
    /**
     * @param list<array{contract: string, quantity: int}> $legs empty when the suggestion is to wait
     */
    public function __construct(
        public Stance $stance,
        public string $text,
        public array $legs = [],
        /** Cash of the order at the bid and ask: positive is a credit. */
        public ?float $netPrice = null,
    ) {
    }

    /**
     * @param list<OrderLeg> $legs
     */
    public static function order(Stance $stance, string $text, array $legs, MarketSnapshot $market): self
    {
        return new self($stance, $text, array_map(static fn (OrderLeg $leg): array => $leg->toArray(), $legs), self::price($legs, $market));
    }

    /**
     * @param list<OrderLeg> $legs
     */
    public static function price(array $legs, MarketSnapshot $market): float
    {
        $cash = 0.0;
        foreach ($legs as $leg) {
            $cash -= $leg->quantity * $market->quote($leg->contract)->fillPrice($leg->quantity) * $leg->contract->multiplier();
        }

        return $cash;
    }
}

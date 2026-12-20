<?php

namespace App\Game;

/**
 * What the player trades for. It sets the delta of the options the coach suggests selling.
 */
enum TradingGoal: string
{
    case Income = 'income';
    case Balanced = 'balanced';
    case Acquire = 'acquire';

    public function title(): string
    {
        return match ($this) {
            self::Income => 'Income: collect theta',
            self::Balanced => 'Balanced',
            self::Acquire => 'Get the stock cheaper',
        };
    }

    public function label(Direction $direction = Direction::Neutral): string
    {
        return \sprintf('%s (%.2fΔ)', $this->title(), $this->targetDelta($direction));
    }

    public function targetDelta(Direction $direction = Direction::Neutral): float
    {
        return match ($this) {
            self::Income => 0.16,
            self::Balanced => 0.30,
            // A bearish buyer sells the put lower, to buy the stock at a lower price.
            self::Acquire => Direction::Bearish === $direction ? 0.30 : 0.45,
        };
    }

    /**
     * @return array<string, string> the target delta by direction, for the plan forms
     */
    public function deltas(): array
    {
        $deltas = [];
        foreach (Direction::cases() as $direction) {
            $deltas[$direction->value] = number_format($this->targetDelta($direction), 2);
        }

        return $deltas;
    }
}

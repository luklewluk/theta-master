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

    public function label(): string
    {
        return match ($this) {
            self::Income => 'Income: collect theta (0.16Δ)',
            self::Balanced => 'Balanced (0.30Δ)',
            self::Acquire => 'Get the stock cheaper (0.45Δ)',
        };
    }

    public function targetDelta(): float
    {
        return match ($this) {
            self::Income => 0.16,
            self::Balanced => 0.30,
            self::Acquire => 0.45,
        };
    }
}

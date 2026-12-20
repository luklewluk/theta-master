<?php

namespace App\Game;

/**
 * The lean of the portfolio. A low strike delta is not delta-neutral by itself: a 0.16Δ short put is +16 delta.
 */
enum Direction: string
{
    case Neutral = 'neutral';
    case Bullish = 'bullish';
    case Bearish = 'bearish';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /**
     * Portfolio delta in dollars, as a fraction of net liquidation.
     *
     * @return array{float, float}
     */
    public function deltaBand(TradingGoal $goal): array
    {
        [$low, $high] = match ($this) {
            self::Neutral => [-0.10, 0.10],
            self::Bullish => [0.0, 0.40],
            self::Bearish => [-0.40, 0.0],
        };

        // Holding the shares is the point of this goal.
        return [$low, TradingGoal::Acquire === $goal ? 1.0 : $high];
    }
}

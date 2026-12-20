<?php

namespace App\Trading;

use App\Market\MarketSnapshot;

/**
 * Risk-based requirement in the spirit of portfolio margin (OCC TIMS): the worst loss of the
 * whole portfolio when the stock moves up to 15% either way and implied vols move.
 */
final class MarginCalculator
{
    public const array SPOT_MOVES = [-0.15, -0.12, -0.09, -0.06, -0.03, 0.0, 0.03, 0.06, 0.09, 0.12, 0.15];
    public const array VOL_FACTORS = [0.8, 1.0, 1.3];
    /** Minimum per short option contract, like the $37.50 floor of portfolio margin. */
    public const float MIN_PER_SHORT_CONTRACT = 37.5;

    /**
     * @param iterable<Position> $positions
     */
    public static function requirement(iterable $positions, MarketSnapshot $market): float
    {
        $book = [];
        $floor = 0.0;
        foreach ($positions as $position) {
            $contract = $position->contract;
            $iv = $market->iv($contract);
            $book[] = [$contract, $position->quantity * $contract->multiplier(), $iv, $market->value($contract, iv: $iv)];
            if (!$contract->isStock() && $position->quantity < 0) {
                $floor += -$position->quantity * self::MIN_PER_SHORT_CONTRACT;
            }
        }
        if ([] === $book) {
            return 0.0;
        }

        $worst = 0.0;
        foreach (self::SPOT_MOVES as $move) {
            foreach (self::VOL_FACTORS as $volFactor) {
                $pnl = 0.0;
                foreach ($book as [$contract, $units, $iv, $now]) {
                    $pnl += $units * ($market->value($contract, 1 + $move, $volFactor, iv: $iv) - $now);
                }
                $worst = min($worst, $pnl);
            }
        }

        return max(-$worst, $floor);
    }
}

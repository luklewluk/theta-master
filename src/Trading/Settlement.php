<?php

namespace App\Trading;

use App\Market\MarketSnapshot;
use App\Market\Rng;
use App\Pricing\OptionRight;

/**
 * Exercise, assignment and expiration. Physical settlement: an exercised option is closed at
 * its intrinsic value and the shares are booked at the spot, which has the same cash effect
 * as paying or receiving the strike.
 */
final class Settlement
{
    /** In-the-money amount from which an expiring option is exercised automatically. */
    public const float AUTO_EXERCISE_THRESHOLD = 0.01;
    /** A short option whose time value is at most this much can be assigned early. */
    public const float EARLY_ASSIGNMENT_TIME_VALUE = 0.02;
    public const float EARLY_ASSIGNMENT_PROBABILITY = 0.5;

    /**
     * Exercises (long) or is assigned on (short) $contracts contracts of a position.
     *
     * @return list<Fill>
     */
    public static function exercise(Portfolio $portfolio, Contract $contract, int $contracts, float $spot, int $day, \DateTimeImmutable $date): array
    {
        $position = $portfolio->position($contract->key());
        if (null === $position || $contract->isStock() || $contracts <= 0) {
            return [];
        }

        $signed = min($contracts, abs($position->quantity)) * ($position->quantity > 0 ? 1 : -1);
        $kind = $signed > 0 ? FillKind::Exercise : FillKind::Assignment;
        $shares = $signed * Contract::MULTIPLIER * (OptionRight::Call === $contract->right ? 1 : -1);

        return [
            $portfolio->apply($contract, -$signed, $contract->intrinsic($spot), 0.0, $kind, $day, $date),
            $portfolio->apply(Contract::stock(), $shares, $spot, 0.0, $kind, $day, $date),
        ];
    }

    /**
     * Settles every option that expires at today's close.
     *
     * @return list<Fill>
     */
    public static function expire(Portfolio $portfolio, MarketSnapshot $market, int $day): array
    {
        $date = $market->state->date;
        $spot = $market->spot();
        $fills = [];
        foreach ($portfolio->sortedPositions() as $position) {
            $contract = $position->contract;
            if ($contract->isStock() || $contract->expiry > $date) {
                continue;
            }
            if ($contract->intrinsic($spot) >= self::AUTO_EXERCISE_THRESHOLD) {
                array_push($fills, ...self::exercise($portfolio, $contract, abs($position->quantity), $spot, $day, $date));
            } else {
                $fills[] = $portfolio->apply($contract, -$position->quantity, 0.0, 0.0, FillKind::Expiration, $day, $date);
            }
        }

        return $fills;
    }

    /**
     * Holders of deep in-the-money American options exercise them when the time value is
     * gone. Each short contract in that state is assigned with some probability.
     *
     * @return list<Fill>
     */
    public static function earlyAssignments(Portfolio $portfolio, MarketSnapshot $market, Rng $rng, int $day): array
    {
        $fills = [];
        foreach ($portfolio->sortedPositions() as $position) {
            $contract = $position->contract;
            if ($contract->isStock() || $position->quantity >= 0 || $contract->expiry <= $market->state->date) {
                continue;
            }
            $intrinsic = $contract->intrinsic($market->spot());
            if ($intrinsic <= 0 || $market->value($contract) - $intrinsic > self::EARLY_ASSIGNMENT_TIME_VALUE) {
                continue;
            }
            $assigned = 0;
            for ($i = 0; $i < -$position->quantity; ++$i) {
                $assigned += $rng->chance(self::EARLY_ASSIGNMENT_PROBABILITY) ? 1 : 0;
            }
            if ($assigned > 0) {
                array_push($fills, ...self::exercise($portfolio, $contract, $assigned, $market->spot(), $day, $market->state->date));
            }
        }

        return $fills;
    }
}

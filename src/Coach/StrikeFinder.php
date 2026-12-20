<?php

namespace App\Coach;

use App\Market\MarketSnapshot;
use App\Market\TradingCalendar;
use App\Pricing\OptionRight;
use App\Trading\Contract;

final class StrikeFinder
{
    /**
     * The listed strike whose delta is nearest to $absDelta. |Delta| is monotonic in the strike, so a binary search is enough.
     */
    public static function byDelta(MarketSnapshot $market, OptionRight $right, \DateTimeImmutable $expiry, float $absDelta): float
    {
        $strikes = $market->strikes($expiry);
        $delta = static fn (int $i): float => abs($market->quote(Contract::option($right, $strikes[$i], $expiry))->greeks->delta);
        $increasing = OptionRight::Put === $right;
        $low = 0;
        $high = \count($strikes) - 1;
        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);
            if (($delta($middle) < $absDelta) === $increasing) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        return abs($delta($low) - $absDelta) <= abs($delta($high) - $absDelta) ? $strikes[$low] : $strikes[$high];
    }

    /**
     * The listed strike nearest to a price.
     */
    public static function nearest(MarketSnapshot $market, \DateTimeImmutable $expiry, float $price): float
    {
        $best = null;
        foreach ($market->strikes($expiry) as $strike) {
            if (null === $best || abs($strike - $price) < abs($best - $price)) {
                $best = $strike;
            }
        }

        return $best;
    }

    /**
     * The listed expiry nearest to a number of calendar days, the monthly one on a tie.
     */
    public static function expiryNear(MarketSnapshot $market, int $days): \DateTimeImmutable
    {
        $best = null;
        $bestScore = null;
        foreach ($market->expiries() as $expiry) {
            $score = abs(TradingCalendar::calendarDays($market->state->date, $expiry) - $days) - (TradingCalendar::isMonthly($expiry) ? 0.5 : 0);
            if (null === $bestScore || $score < $bestScore) {
                [$best, $bestScore] = [$expiry, $score];
            }
        }

        return $best;
    }
}

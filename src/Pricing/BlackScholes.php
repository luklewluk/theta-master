<?php

namespace App\Pricing;

use App\Pricing\Math\Normal;

/**
 * Generalized Black-Scholes-Merton for European options, with cost of carry b = r - q.
 */
final class BlackScholes
{
    public static function price(OptionRight $right, float $spot, float $strike, float $t, float $r, float $b, float $vol): float
    {
        if ($t <= 0.0 || $vol <= 0.0) {
            return $right->intrinsic($spot * exp(($b - $r) * max($t, 0.0)), $strike * exp(-$r * max($t, 0.0)));
        }

        $sqrtT = sqrt($t);
        $d1 = (log($spot / $strike) + ($b + 0.5 * $vol * $vol) * $t) / ($vol * $sqrtT);
        $d2 = $d1 - $vol * $sqrtT;
        $carry = exp(($b - $r) * $t);
        $discount = exp(-$r * $t);

        return OptionRight::Call === $right
            ? $spot * $carry * Normal::cdf($d1) - $strike * $discount * Normal::cdf($d2)
            : $strike * $discount * Normal::cdf(-$d2) - $spot * $carry * Normal::cdf(-$d1);
    }

    /**
     * Analytic greeks, in the units of {@see Greeks}. Used as a test oracle and for skew metrics.
     */
    public static function delta(OptionRight $right, float $spot, float $strike, float $t, float $r, float $b, float $vol): float
    {
        $d1 = (log($spot / $strike) + ($b + 0.5 * $vol * $vol) * $t) / ($vol * sqrt($t));
        $carry = exp(($b - $r) * $t);

        return OptionRight::Call === $right ? $carry * Normal::cdf($d1) : $carry * (Normal::cdf($d1) - 1);
    }

    public static function gamma(float $spot, float $strike, float $t, float $r, float $b, float $vol): float
    {
        $d1 = (log($spot / $strike) + ($b + 0.5 * $vol * $vol) * $t) / ($vol * sqrt($t));

        return exp(($b - $r) * $t) * Normal::pdf($d1) / ($spot * $vol * sqrt($t));
    }

    /** Per 1 vol point. */
    public static function vega(float $spot, float $strike, float $t, float $r, float $b, float $vol): float
    {
        $d1 = (log($spot / $strike) + ($b + 0.5 * $vol * $vol) * $t) / ($vol * sqrt($t));

        return $spot * exp(($b - $r) * $t) * Normal::pdf($d1) * sqrt($t) / 100;
    }

    /**
     * Strike whose call (or put) delta equals the given value, used to read 25-delta vols.
     */
    public static function strikeForDelta(OptionRight $right, float $delta, float $spot, float $t, float $r, float $b, float $vol): float
    {
        $carry = exp(($b - $r) * $t);
        $nd1 = OptionRight::Call === $right ? $delta / $carry : 1 + $delta / $carry;
        $d1 = Normal::inverseCdf(min(max($nd1, 1e-9), 1 - 1e-9));

        return $spot * exp(-$d1 * $vol * sqrt($t) + ($b + 0.5 * $vol * $vol) * $t);
    }
}

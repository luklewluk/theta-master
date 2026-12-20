<?php

namespace App\Pricing;

use App\Pricing\Math\Normal;

/**
 * American option price with the Bjerksund-Stensland (2002) closed-form approximation.
 *
 * Reference: P. Bjerksund, G. Stensland, "Closed Form Valuation of American Options",
 * 2002, and E. G. Haug, "The Complete Guide to Option Pricing Formulas", 2nd ed., 2.6.3.
 * The terms alpha * S^beta are computed as (I - X) * (S / I)^beta to avoid overflow.
 */
final class BjerksundStensland
{
    private const float MIN_TIME = 1e-8;

    public static function price(OptionRight $right, float $spot, float $strike, float $t, float $r, float $b, float $vol): float
    {
        if ($t <= self::MIN_TIME) {
            return $right->intrinsic($spot, $strike);
        }

        $value = OptionRight::Call === $right
            ? self::call($spot, $strike, $t, $r, $b, $vol)
            : self::call($strike, $spot, $t, $r - $b, -$b, $vol);

        return max($value, $right->intrinsic($spot, $strike));
    }

    private static function call(float $s, float $x, float $t, float $r, float $b, float $v): float
    {
        if ($b >= $r) {
            return BlackScholes::price(OptionRight::Call, $s, $x, $t, $r, $b, $v);
        }

        $v2 = $v * $v;
        $t1 = 0.5 * (sqrt(5) - 1) * $t;
        $beta = (0.5 - $b / $v2) + sqrt(($b / $v2 - 0.5) ** 2 + 2 * $r / $v2);
        $bInfinity = $beta / ($beta - 1) * $x;
        $b0 = max($x, $r / ($r - $b) * $x);

        $ht1 = -($b * $t1 + 2 * $v * sqrt($t1)) * $x * $x / (($bInfinity - $b0) * $b0);
        $ht2 = -($b * $t + 2 * $v * sqrt($t)) * $x * $x / (($bInfinity - $b0) * $b0);
        $i1 = $b0 + ($bInfinity - $b0) * (1 - exp($ht1));
        $i2 = $b0 + ($bInfinity - $b0) * (1 - exp($ht2));

        if ($s >= $i2) {
            return $s - $x;
        }

        $alpha1S = ($i1 - $x) * ($s / $i1) ** $beta;
        $alpha2S = ($i2 - $x) * ($s / $i2) ** $beta;

        return $alpha2S
            - $alpha2S * self::phi($s, $t1, $beta, $i2, $i2, $r, $b, $v)
            + $s * self::phi($s, $t1, 1, $i2, $i2, $r, $b, $v)
            - $s * self::phi($s, $t1, 1, $i1, $i2, $r, $b, $v)
            - $x * self::phi($s, $t1, 0, $i2, $i2, $r, $b, $v)
            + $x * self::phi($s, $t1, 0, $i1, $i2, $r, $b, $v)
            + $alpha1S * self::phi($s, $t1, $beta, $i1, $i2, $r, $b, $v)
            - $alpha1S * self::ksi($s, $t, $beta, $i1, $i2, $i1, $t1, $r, $b, $v)
            + $s * self::ksi($s, $t, 1, $i1, $i2, $i1, $t1, $r, $b, $v)
            - $s * self::ksi($s, $t, 1, $x, $i2, $i1, $t1, $r, $b, $v)
            - $x * self::ksi($s, $t, 0, $i1, $i2, $i1, $t1, $r, $b, $v)
            + $x * self::ksi($s, $t, 0, $x, $i2, $i1, $t1, $r, $b, $v);
    }

    /** Haug's phi() divided by S^gamma. */
    private static function phi(float $s, float $t, float $gamma, float $h, float $i, float $r, float $b, float $v): float
    {
        $v2 = $v * $v;
        $lambda = -$r + $gamma * $b + 0.5 * $gamma * ($gamma - 1) * $v2;
        $kappa = 2 * $b / $v2 + 2 * $gamma - 1;
        $drift = ($b + ($gamma - 0.5) * $v2) * $t;
        $den = $v * sqrt($t);
        $d = -(log($s / $h) + $drift) / $den;
        $d2 = -(log($i * $i / ($s * $h)) + $drift) / $den;

        return exp($lambda * $t) * (Normal::cdf($d) - ($i / $s) ** $kappa * Normal::cdf($d2));
    }

    /** Haug's ksi() divided by S^gamma. */
    private static function ksi(float $s, float $t2, float $gamma, float $h, float $i2, float $i1, float $t1, float $r, float $b, float $v): float
    {
        $v2 = $v * $v;
        $mu = $b + ($gamma - 0.5) * $v2;
        $den1 = $v * sqrt($t1);
        $den2 = $v * sqrt($t2);

        $e1 = (log($s / $i1) + $mu * $t1) / $den1;
        $e2 = (log($i2 * $i2 / ($s * $i1)) + $mu * $t1) / $den1;
        $e3 = (log($s / $i1) - $mu * $t1) / $den1;
        $e4 = (log($i2 * $i2 / ($s * $i1)) - $mu * $t1) / $den1;

        $f1 = (log($s / $h) + $mu * $t2) / $den2;
        $f2 = (log($i2 * $i2 / ($s * $h)) + $mu * $t2) / $den2;
        $f3 = (log($i1 * $i1 / ($s * $h)) + $mu * $t2) / $den2;
        $f4 = (log($s * $i1 * $i1 / ($h * $i2 * $i2)) + $mu * $t2) / $den2;

        $rho = sqrt($t1 / $t2);
        $lambda = -$r + $gamma * $b + 0.5 * $gamma * ($gamma - 1) * $v2;
        $kappa = 2 * $b / $v2 + 2 * $gamma - 1;

        return exp($lambda * $t2) * (
            Normal::bivariateCdf(-$e1, -$f1, $rho)
            - ($i2 / $s) ** $kappa * Normal::bivariateCdf(-$e2, -$f2, $rho)
            - ($i1 / $s) ** $kappa * Normal::bivariateCdf(-$e3, -$f3, -$rho)
            + ($i1 / $i2) ** $kappa * Normal::bivariateCdf(-$e4, -$f4, -$rho)
        );
    }
}

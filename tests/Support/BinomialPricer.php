<?php

namespace App\Tests\Support;

use App\Pricing\OptionRight;

/**
 * Cox-Ross-Rubinstein tree, the reference price of American options in tests.
 * Averages two consecutive step counts to damp the odd/even oscillation.
 */
final class BinomialPricer
{
    public static function american(OptionRight $right, float $spot, float $strike, float $t, float $r, float $q, float $vol, int $steps = 1500): float
    {
        return (self::tree($right, $spot, $strike, $t, $r, $q, $vol, $steps) + self::tree($right, $spot, $strike, $t, $r, $q, $vol, $steps + 1)) / 2;
    }

    private static function tree(OptionRight $right, float $spot, float $strike, float $t, float $r, float $q, float $vol, int $steps): float
    {
        $dt = $t / $steps;
        $u = exp($vol * sqrt($dt));
        $d = 1 / $u;
        $p = (exp(($r - $q) * $dt) - $d) / ($u - $d);
        $disc = exp(-$r * $dt);
        $pu = $disc * $p;
        $pd = $disc * (1 - $p);

        $values = [];
        for ($i = 0; $i <= $steps; ++$i) {
            $values[$i] = $right->intrinsic($spot * $u ** ($steps - 2 * $i), $strike);
        }
        for ($n = $steps - 1; $n >= 0; --$n) {
            for ($i = 0; $i <= $n; ++$i) {
                $continuation = $pu * $values[$i] + $pd * $values[$i + 1];
                $exercise = $right->intrinsic($spot * $u ** ($n - 2 * $i), $strike);
                $values[$i] = max($continuation, $exercise);
            }
        }

        return $values[0];
    }
}

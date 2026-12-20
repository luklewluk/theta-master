<?php

namespace App\Tests\Pricing;

use App\Pricing\BjerksundStensland;
use App\Pricing\BlackScholes;
use App\Pricing\OptionRight;
use App\Tests\Support\BinomialPricer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BjerksundStenslandTest extends TestCase
{
    #[DataProvider('cases')]
    public function testMatchesBinomialTree(OptionRight $right, float $spot, float $strike, float $t, float $r, float $q, float $vol): void
    {
        $expected = BinomialPricer::american($right, $spot, $strike, $t, $r, $q, $vol);
        $actual = BjerksundStensland::price($right, $spot, $strike, $t, $r, $r - $q, $vol);

        // Bjerksund-Stensland values a feasible exercise policy, so it is a lower bound within about 1%.
        self::assertLessThanOrEqual($expected + 0.01, $actual);
        self::assertEqualsWithDelta($expected, $actual, max(0.02, 0.008 * $expected));
    }

    #[DataProvider('cases')]
    public function testIsWorthAtLeastEuropeanAndIntrinsic(OptionRight $right, float $spot, float $strike, float $t, float $r, float $q, float $vol): void
    {
        $american = BjerksundStensland::price($right, $spot, $strike, $t, $r, $r - $q, $vol);

        self::assertGreaterThanOrEqual(BlackScholes::price($right, $spot, $strike, $t, $r, $r - $q, $vol) - 1e-9, $american);
        self::assertGreaterThanOrEqual($right->intrinsic($spot, $strike), $american);
    }

    public function testCallWithoutDividendEqualsEuropeanCall(): void
    {
        self::assertEqualsWithDelta(
            BlackScholes::price(OptionRight::Call, 100, 105, 0.5, 0.05, 0.05, 0.3),
            BjerksundStensland::price(OptionRight::Call, 100, 105, 0.5, 0.05, 0.05, 0.3),
            1e-12,
        );
    }

    public function testDeepInTheMoneyPutIsExercised(): void
    {
        self::assertSame(40.0, BjerksundStensland::price(OptionRight::Put, 60, 100, 0.25, 0.08, 0.08, 0.2));
    }

    public function testExpiredOptionIsWorthIntrinsic(): void
    {
        self::assertSame(5.0, BjerksundStensland::price(OptionRight::Put, 95, 100, 0.0, 0.04, 0.03, 0.3));
        self::assertSame(0.0, BjerksundStensland::price(OptionRight::Call, 95, 100, 0.0, 0.04, 0.03, 0.3));
    }

    public static function cases(): iterable
    {
        foreach ([OptionRight::Call, OptionRight::Put] as $right) {
            foreach ([[100, 100], [100, 90], [100, 110], [100, 70], [100, 130]] as [$spot, $strike]) {
                foreach ([[0.02, 0.25], [0.25, 0.3], [1.0, 0.45]] as [$t, $vol]) {
                    foreach ([[0.05, 0.0], [0.04, 0.03], [0.02, 0.06]] as [$r, $q]) {
                        yield sprintf('%s S=%d K=%d T=%.2f v=%.2f r=%.2f q=%.2f', $right->name, $spot, $strike, $t, $vol, $r, $q) => [$right, $spot, $strike, $t, $r, $q, $vol];
                    }
                }
            }
        }
    }
}

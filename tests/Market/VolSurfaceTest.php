<?php

namespace App\Tests\Market;

use App\Market\EarningsEvent;
use App\Market\TradingCalendar;
use App\Market\VolSurface;
use App\Pricing\BlackScholes;
use App\Pricing\OptionRight;
use App\Tests\Support\MarketFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VolSurfaceTest extends TestCase
{
    /**
     * Call prices must be convex in strike: the implied density is never negative.
     */
    #[DataProvider('shapes')]
    public function testSmileHasNoButterflyArbitrage(float $skew, float $smile, float $t): void
    {
        $surface = new VolSurface(MarketFixture::state(skew: $skew, smile: $smile), MarketFixture::parameters());
        $price = static fn (float $k): float => BlackScholes::price(OptionRight::Call, 100, $k, $t, 0.04, 0.03, $surface->vol($k, $t));

        for ($k = 40.0; $k <= 200.0; $k += 1.0) {
            self::assertGreaterThanOrEqual(-1e-9, $price($k - 0.5) - 2 * $price($k) + $price($k + 0.5), "strike $k");
        }
    }

    #[DataProvider('skews')]
    public function testTotalVarianceGrowsWithMaturity(float $skew, float $smile): void
    {
        $surface = new VolSurface(MarketFixture::state(vol: 0.6, longRunVol: 0.25, skew: $skew, smile: $smile), MarketFixture::parameters());

        foreach ([70.0, 100.0, 130.0] as $strike) {
            $previous = 0.0;
            for ($days = 1; $days <= 730; ++$days) {
                $t = $days / 365;
                $total = $surface->vol($strike, $t) ** 2 * $t;
                self::assertGreaterThanOrEqual($previous, $total);
                $previous = $total;
            }
        }
    }

    public function testTermStructureIsInContangoWhenVolIsLowAndInBackwardationAfterASpike(): void
    {
        $calm = new VolSurface(MarketFixture::state(vol: 0.18, longRunVol: 0.3), MarketFixture::parameters());
        $spike = new VolSurface(MarketFixture::state(vol: 0.7, longRunVol: 0.3), MarketFixture::parameters());

        self::assertGreaterThan($calm->atmVol(30 / 365), $calm->atmVol(180 / 365));
        self::assertLessThan($spike->atmVol(30 / 365), $spike->atmVol(180 / 365));
    }

    public function testEarningsAddVarianceOnlyToExpiriesAfterTheEvent(): void
    {
        $event = new EarningsEvent(TradingCalendar::date('2027-01-14'), 0.06);
        $surface = new VolSurface(MarketFixture::state(earnings: $event), MarketFixture::parameters());
        $plain = new VolSurface(MarketFixture::state(), MarketFixture::parameters());

        $before = 9 / 365;
        $after = 10 / 365;
        self::assertEqualsWithDelta($plain->atmTotalVariance($before), $surface->atmTotalVariance($before), 1e-12);
        self::assertEqualsWithDelta($plain->atmTotalVariance($after) + $event->variance(), $surface->atmTotalVariance($after), 1e-12);
        self::assertGreaterThan($surface->atmVol(60 / 365), $surface->atmVol($after));
    }

    public function testAtmVolWithoutEventsLeavesTheEarningsOut(): void
    {
        $event = new EarningsEvent(TradingCalendar::date('2027-01-14'), 0.06);
        $surface = new VolSurface(MarketFixture::state(earnings: $event), MarketFixture::parameters());
        $plain = new VolSurface(MarketFixture::state(), MarketFixture::parameters());

        self::assertLessThan($surface->atmVol(30 / 365), $surface->atmVol(30 / 365, false));
        self::assertEqualsWithDelta($plain->atmVol(30 / 365), $surface->atmVol(30 / 365, false), 1e-12);
    }

    public function testPutSkewMakesDownsideVolHigher(): void
    {
        $surface = new VolSurface(MarketFixture::state(skew: -0.4), MarketFixture::parameters());

        self::assertGreaterThan($surface->vol(110, 0.25), $surface->vol(90, 0.25));
        self::assertLessThan(0, $surface->riskReversal25(30 / 365));
        self::assertGreaterThan(0, $surface->butterfly25(30 / 365));
    }

    public function testConvexityGrowsIntoTheWings(): void
    {
        $surface = new VolSurface(MarketFixture::state(skew: -0.4), MarketFixture::parameters());

        self::assertGreaterThan($surface->butterfly25(30 / 365), $surface->butterfly10(30 / 365));
    }

    public function testALargerSmileGivesMoreConvexity(): void
    {
        $flat = new VolSurface(MarketFixture::state(skew: -0.4, smile: 0.5), MarketFixture::parameters());
        $curved = new VolSurface(MarketFixture::state(skew: -0.4, smile: 1.2), MarketFixture::parameters());

        self::assertGreaterThan($flat->butterfly25(30 / 365), $curved->butterfly25(30 / 365));
    }

    public static function shapes(): iterable
    {
        yield 'put skew, 1 week' => [-0.6, 1.2, 7 / 365];
        yield 'put skew, 3 months' => [-0.4, 0.9, 0.25];
        yield 'call skew, 1 month' => [0.5, 1.2, 30 / 365];
        yield 'flat, 2 years' => [0.0, 0.5, 2.0];
    }

    public static function skews(): iterable
    {
        foreach (self::shapes() as $name => [$skew, $smile]) {
            yield $name => [$skew, $smile];
        }
    }
}

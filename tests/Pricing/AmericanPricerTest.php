<?php

namespace App\Tests\Pricing;

use App\Pricing\AmericanPricer;
use App\Pricing\BlackScholes;
use App\Pricing\OptionRight;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AmericanPricerTest extends TestCase
{
    /**
     * Without dividends an American call is a European call, so the numerical greeks must match the analytic ones.
     */
    #[DataProvider('calls')]
    public function testGreeksMatchAnalyticValuesForEuropeanEquivalentCall(float $spot, float $strike, float $t, float $vol): void
    {
        $r = 0.04;
        $greeks = AmericanPricer::greeks(OptionRight::Call, $spot, $strike, $t, $r, 0.0, $vol, true);

        self::assertEqualsWithDelta(BlackScholes::price(OptionRight::Call, $spot, $strike, $t, $r, $r, $vol), $greeks->price, 1e-10);
        self::assertEqualsWithDelta(BlackScholes::delta(OptionRight::Call, $spot, $strike, $t, $r, $r, $vol), $greeks->delta, 1e-5);
        self::assertEqualsWithDelta(BlackScholes::gamma($spot, $strike, $t, $r, $r, $vol), $greeks->gamma, 1e-5);
        self::assertEqualsWithDelta(BlackScholes::vega($spot, $strike, $t, $r, $r, $vol), $greeks->vega, 1e-4);

        $tomorrow = BlackScholes::price(OptionRight::Call, $spot, $strike, $t - 1 / 365, $r, $r, $vol);
        self::assertEqualsWithDelta($tomorrow - $greeks->price, $greeks->theta, 1e-10);

        // Second-order greeks against finite differences of the analytic first-order greeks.
        $h = 0.0001;
        $vanna = (BlackScholes::delta(OptionRight::Call, $spot, $strike, $t, $r, $r, $vol + $h) - BlackScholes::delta(OptionRight::Call, $spot, $strike, $t, $r, $r, $vol - $h)) / (2 * $h) / 100;
        $vomma = (BlackScholes::vega($spot, $strike, $t, $r, $r, $vol + $h) - BlackScholes::vega($spot, $strike, $t, $r, $r, $vol - $h)) / (2 * $h) / 100;
        $zomma = (BlackScholes::gamma($spot, $strike, $t, $r, $r, $vol + $h) - BlackScholes::gamma($spot, $strike, $t, $r, $r, $vol - $h)) / (2 * $h) / 100;
        self::assertEqualsWithDelta($vanna, $greeks->vanna, 1e-4);
        self::assertEqualsWithDelta($vomma, $greeks->vomma, 1e-4);
        self::assertEqualsWithDelta($zomma, $greeks->zomma, 1e-5);
    }

    public function testPutGreeksHaveExpectedSigns(): void
    {
        $greeks = AmericanPricer::greeks(OptionRight::Put, 100, 100, 0.25, 0.04, 0.01, 0.3, true);

        self::assertLessThan(0, $greeks->delta);
        self::assertGreaterThan(0, $greeks->gamma);
        self::assertLessThan(0, $greeks->theta);
        self::assertGreaterThan(0, $greeks->vega);
        self::assertLessThan(0, $greeks->rho);
        self::assertGreaterThan(0, $greeks->psi);
    }

    public function testExercisedPutHasNoTimeValue(): void
    {
        $greeks = AmericanPricer::greeks(OptionRight::Put, 60, 100, 0.25, 0.08, 0.0, 0.2);

        self::assertSame(40.0, $greeks->price);
        self::assertEqualsWithDelta(-1.0, $greeks->delta, 1e-9);
        self::assertEqualsWithDelta(0.0, $greeks->theta, 1e-9);
    }

    public static function calls(): iterable
    {
        yield 'atm 3m' => [100.0, 100.0, 0.25, 0.3];
        yield 'otm 1m' => [100.0, 110.0, 30 / 365, 0.4];
        yield 'itm 1y' => [100.0, 85.0, 1.0, 0.25];
    }
}

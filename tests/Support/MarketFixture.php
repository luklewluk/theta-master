<?php

namespace App\Tests\Support;

use App\Market\EarningsEvent;
use App\Market\MarketParameters;
use App\Market\MarketState;
use App\Market\Regime;
use App\Market\TradingCalendar;

final class MarketFixture
{
    public static function parameters(float $baseVol = 0.3, float $r = 0.04, float $q = 0.01, bool $earnings = true): MarketParameters
    {
        return new MarketParameters(
            baseVol: $baseVol,
            kappa: 3.5,
            volOfVol: 0.5,
            spotVolCorrelation: -0.7,
            drift: 0.05,
            skewMean: -0.35,
            smileMean: 0.8,
            vrpMean: 1.15,
            jumpIntensity: 2.0,
            jumpMean: -0.025,
            jumpStd: 0.035,
            earningsMove: 0.05,
            riskFreeRate: $r,
            dividendYield: $q,
            earningsEnabled: $earnings,
        );
    }

    public static function state(string $date = '2027-01-04', float $spot = 100.0, float $vol = 0.3, ?float $longRunVol = null, ?EarningsEvent $earnings = null, float $skew = -0.35, float $smile = 0.8): MarketState
    {
        return new MarketState(
            date: TradingCalendar::date($date),
            spot: $spot,
            variance: $vol ** 2,
            marketLongRunVariance: ($longRunVol ?? $vol) ** 2,
            skew: $skew,
            smile: $smile,
            vrp: 1.15,
            termTilt: 0.0,
            squeeze: 0.0,
            regime: Regime::Normal,
            nextEarnings: $earnings,
        );
    }
}

<?php

namespace App\Tests\Support;

use App\Market\MarketSnapshot;
use App\Market\TradingCalendar;
use App\Pricing\OptionRight;
use App\Trading\Contract;

final class TradingFixture
{
    public static function market(float $spot = 100.0, float $spreadFactor = 1.0, float $r = 0.04, float $q = 0.01, string $date = '2027-01-04', float $vol = 0.3): MarketSnapshot
    {
        return new MarketSnapshot(MarketFixture::state(date: $date, spot: $spot, vol: $vol), MarketFixture::parameters(r: $r, q: $q), $spreadFactor);
    }

    public static function call(float $strike, string $expiry = '2027-02-19'): Contract
    {
        return Contract::option(OptionRight::Call, $strike, TradingCalendar::date($expiry));
    }

    public static function put(float $strike, string $expiry = '2027-02-19'): Contract
    {
        return Contract::option(OptionRight::Put, $strike, TradingCalendar::date($expiry));
    }
}

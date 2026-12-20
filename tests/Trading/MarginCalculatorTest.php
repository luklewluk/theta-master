<?php

namespace App\Tests\Trading;

use App\Market\TradingCalendar;
use App\Tests\Support\TradingFixture;
use App\Trading\Contract;
use App\Trading\MarginCalculator;
use App\Trading\Position;
use PHPUnit\Framework\TestCase;

final class MarginCalculatorTest extends TestCase
{
    public function testLongStockRequiresTheFifteenPercentDownMove(): void
    {
        $requirement = MarginCalculator::requirement([new Position(Contract::stock(), 100, 100, 0)], TradingFixture::market(100));

        self::assertEqualsWithDelta(1_500, $requirement, 1e-9);
    }

    public function testCoveredCallNeedsLessThanTheStockAlone(): void
    {
        $market = TradingFixture::market(100);
        $stock = new Position(Contract::stock(), 100, 100, 0);
        $call = new Position(TradingFixture::call(105), -1, 2, 0);

        self::assertLessThan(MarginCalculator::requirement([$stock], $market), MarginCalculator::requirement([$stock, $call], $market));
    }

    public function testFarOutOfTheMoneyShortOptionPaysTheMinimum(): void
    {
        $market = TradingFixture::market(100);
        $put = new Position(TradingFixture::put(40, '2027-01-08'), -2, 0.01, 0);

        self::assertEqualsWithDelta(2 * MarginCalculator::MIN_PER_SHORT_CONTRACT, MarginCalculator::requirement([$put], $market), 1e-6);
    }

    public function testEmptyPortfolioNeedsNothing(): void
    {
        self::assertSame(0.0, MarginCalculator::requirement([], TradingFixture::market()));
        self::assertNotNull(TradingCalendar::date('2027-01-04'));
    }
}

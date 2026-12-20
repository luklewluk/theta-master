<?php

namespace App\Tests\Trading;

use App\Market\TradingCalendar;
use App\Tests\Support\TradingFixture;
use App\Trading\Contract;
use App\Trading\FillKind;
use App\Trading\Portfolio;
use PHPUnit\Framework\TestCase;

final class PortfolioTest extends TestCase
{
    public function testNetsFillsAndRealizesPnlOnTheClosedPart(): void
    {
        $portfolio = new Portfolio(10_000);
        $call = TradingFixture::call(100);
        $date = TradingCalendar::date('2027-01-04');

        $portfolio->apply($call, 2, 3.0, 1.3, FillKind::Trade, 0, $date);
        $portfolio->apply($call, 2, 4.0, 1.3, FillKind::Trade, 1, $date);
        self::assertSame(4, $portfolio->quantity($call->key()));
        self::assertEqualsWithDelta(3.5, $portfolio->position($call->key())->averagePrice, 1e-12);

        $fill = $portfolio->apply($call, -3, 5.0, 1.95, FillKind::Trade, 2, $date);
        self::assertEqualsWithDelta(3 * 1.5 * 100, $fill->realizedPnl, 1e-9);
        self::assertSame(1, $portfolio->quantity($call->key()));

        $portfolio->apply($call, -3, 6.0, 1.95, FillKind::Trade, 3, $date);
        self::assertSame(-2, $portfolio->quantity($call->key()), 'the position flipped to short');
        self::assertEqualsWithDelta(6.0, $portfolio->position($call->key())->averagePrice, 1e-12);
        self::assertEqualsWithDelta(450 + 250, $portfolio->realizedPnl, 1e-9);

        $expectedCash = 10_000 - 600 - 800 + 1500 + 1800 - (1.3 + 1.3 + 1.95 + 1.95);
        self::assertEqualsWithDelta($expectedCash, $portfolio->cash, 1e-9);
    }

    public function testStockUsesAMultiplierOfOne(): void
    {
        $portfolio = new Portfolio(10_000);
        $portfolio->apply(Contract::stock(), 50, 100.0, 0.0, FillKind::Trade, 0, TradingCalendar::date('2027-01-04'));

        self::assertEqualsWithDelta(5_000, $portfolio->cash, 1e-9);
        self::assertEqualsWithDelta(10_000, $portfolio->netLiquidation(TradingFixture::market(100)), 1e-9);
    }

    public function testCloneDoesNotShareOpenPositions(): void
    {
        $portfolio = new Portfolio(10_000);
        $call = TradingFixture::call(100);
        $portfolio->apply($call, 1, 3.0, 0.0, FillKind::Trade, 0, TradingCalendar::date('2027-01-04'));

        $copy = clone $portfolio;
        $copy->apply($call, 1, 3.0, 0.0, FillKind::Trade, 0, TradingCalendar::date('2027-01-04'));

        self::assertSame(1, $portfolio->quantity($call->key()));
        self::assertSame(2, $copy->quantity($call->key()));
    }
}

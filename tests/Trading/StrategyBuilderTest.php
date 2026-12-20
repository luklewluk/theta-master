<?php

namespace App\Tests\Trading;

use App\Market\TradingCalendar;
use App\Pricing\OptionRight;
use App\Tests\Support\TradingFixture;
use App\Trading\FillKind;
use App\Trading\OrderLeg;
use App\Trading\Portfolio;
use App\Trading\Strategy;
use App\Trading\StrategyBuilder;
use PHPUnit\Framework\TestCase;

final class StrategyBuilderTest extends TestCase
{
    public function testIronCondorHasFourLegsAroundTheCenter(): void
    {
        $market = TradingFixture::market(100);
        $expiry = TradingCalendar::date('2027-02-19');

        $legs = StrategyBuilder::build(Strategy::IronCondor, $market, $expiry, null, 100, 2, 3);

        self::assertSame(['P|2027-02-19|90', 'P|2027-02-19|95', 'C|2027-02-19|105', 'C|2027-02-19|110'], array_map(static fn (OrderLeg $l) => $l->contract->key(), $legs));
        self::assertSame([3, -3, -3, 3], array_map(static fn (OrderLeg $l) => $l->quantity, $legs));
    }

    public function testCalendarBuysTheBackMonth(): void
    {
        $market = TradingFixture::market(100);

        $legs = StrategyBuilder::build(Strategy::PutCalendar, $market, TradingCalendar::date('2027-01-15'), null, null, 1, 1);

        self::assertSame('2027-01-15', $legs[0]->contract->expiry->format('Y-m-d'));
        self::assertSame(-1, $legs[0]->quantity);
        self::assertGreaterThanOrEqual(28, TradingCalendar::calendarDays($legs[0]->contract->expiry, $legs[1]->contract->expiry));
        self::assertSame(OptionRight::Put, $legs[1]->contract->right);
        self::assertSame(1, $legs[1]->quantity);
    }

    public function testCoveredCallBuysOneHundredSharesPerContract(): void
    {
        $legs = StrategyBuilder::build(Strategy::CoveredCall, TradingFixture::market(100), TradingCalendar::date('2027-02-19'), null, null, 1, 2);

        self::assertTrue($legs[0]->contract->isStock());
        self::assertSame(200, $legs[0]->quantity);
        self::assertSame(-2, $legs[1]->quantity);
    }

    public function testEveryTemplateBuilds(): void
    {
        $market = TradingFixture::market(100);
        foreach (Strategy::cases() as $strategy) {
            $legs = StrategyBuilder::build($strategy, $market, TradingCalendar::date('2027-02-19'), null, null, 1, 1);
            self::assertCount(\count($strategy->legs()), $legs, $strategy->value);
        }
    }

    public function testRollMovesAPositionToTheNextExpiry(): void
    {
        $market = TradingFixture::market(100);
        $portfolio = new Portfolio(100_000);
        $put = TradingFixture::put(95, '2027-01-15');
        $portfolio->apply($put, -2, 1.0, 0, FillKind::Trade, 0, $market->state->date);

        $legs = StrategyBuilder::roll($portfolio, $market, [$put->key()], 1, -1);

        self::assertSame($put->key(), $legs[0]->contract->key());
        self::assertSame(2, $legs[0]->quantity, 'buys back the short put');
        self::assertSame('P|2027-01-22|92.5', $legs[1]->contract->key());
        self::assertSame(-2, $legs[1]->quantity);
    }
}

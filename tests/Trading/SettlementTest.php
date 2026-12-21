<?php

namespace App\Tests\Trading;

use App\Market\Rng;
use App\Tests\Support\TradingFixture;
use App\Trading\Contract;
use App\Trading\FillKind;
use App\Trading\Portfolio;
use App\Trading\Settlement;
use PHPUnit\Framework\TestCase;

final class SettlementTest extends TestCase
{
    public function testExpiringInTheMoneyLongCallBuysSharesAtTheStrike(): void
    {
        $market = TradingFixture::market(110, date: '2027-02-19');
        $portfolio = new Portfolio(50_000);
        $call = TradingFixture::call(100);
        $portfolio->apply($call, 2, 4.0, 0, FillKind::Trade, 0, $market->state->date);
        $cash = $portfolio->cash;

        Settlement::expire($portfolio, $market, 10);

        self::assertNull($portfolio->position($call->key()));
        self::assertSame(200, $portfolio->quantity(Contract::STOCK_KEY));
        self::assertSame(100.0, $portfolio->position(Contract::STOCK_KEY)->averagePrice);
        self::assertEqualsWithDelta($cash - 200 * 100, $portfolio->cash, 1e-9, 'pays the strike');
        self::assertEqualsWithDelta(-2 * 100 * 4, $portfolio->realizedPnl, 1e-9, 'the premium paid');
    }

    public function testAnAssignedShortPutBooksTheSharesAtTheStrikeAndKeepsThePremium(): void
    {
        $market = TradingFixture::market(90, date: '2027-02-19');
        $portfolio = new Portfolio(50_000);
        $put = TradingFixture::put(100);
        $portfolio->apply($put, -1, 3.0, 0, FillKind::Trade, 0, $market->state->date);
        $cash = $portfolio->cash;

        $fills = Settlement::expire($portfolio, $market, 10);

        self::assertSame(100.0, $fills[1]->price);
        self::assertSame(100.0, $portfolio->position(Contract::STOCK_KEY)->averagePrice);
        self::assertEqualsWithDelta(300, $portfolio->realizedPnl, 1e-9);
        self::assertEqualsWithDelta($cash - 100 * 100, $portfolio->cash, 1e-9);
    }

    public function testShortPutAssignedAtExpiryDeliversShares(): void
    {
        $market = TradingFixture::market(90, date: '2027-02-19');
        $portfolio = new Portfolio(50_000);
        $put = TradingFixture::put(100);
        $portfolio->apply($put, -1, 3.0, 0, FillKind::Trade, 0, $market->state->date);
        $cash = $portfolio->cash;

        $fills = Settlement::expire($portfolio, $market, 10);

        self::assertSame(FillKind::Assignment, $fills[0]->kind);
        self::assertSame(100, $portfolio->quantity(Contract::STOCK_KEY));
        self::assertEqualsWithDelta($cash - 100 * 100, $portfolio->cash, 1e-9, 'pays the strike');
    }

    public function testOutOfTheMoneyOptionsExpireWorthless(): void
    {
        $market = TradingFixture::market(100, date: '2027-02-19');
        $portfolio = new Portfolio(50_000);
        $portfolio->apply(TradingFixture::call(105), -1, 2.0, 0, FillKind::Trade, 0, $market->state->date);
        $portfolio->apply(TradingFixture::put(95), 1, 2.0, 0, FillKind::Trade, 0, $market->state->date);
        $portfolio->apply(TradingFixture::put(95, '2027-03-19'), 1, 2.0, 0, FillKind::Trade, 0, $market->state->date);

        $fills = Settlement::expire($portfolio, $market, 10);

        self::assertCount(2, $fills);
        self::assertSame(FillKind::Expiration, $fills[0]->kind);
        self::assertCount(1, $portfolio->positions, 'the March put stays open');
        self::assertSame(0, $portfolio->quantity(Contract::STOCK_KEY));
    }

    public function testDeepInTheMoneyShortPutWithoutTimeValueGetsAssignedEarly(): void
    {
        $market = TradingFixture::market(60, r: 0.08, q: 0.0);
        $portfolio = new Portfolio(50_000);
        $put = TradingFixture::put(100, '2027-04-16');
        $portfolio->apply($put, -10, 40.0, 0, FillKind::Trade, 0, $market->state->date);

        Settlement::earlyAssignments($portfolio, $market, new Rng(7), 3);

        $assigned = 10 + $portfolio->quantity($put->key());
        self::assertGreaterThan(0, $assigned);
        self::assertLessThan(10, $assigned);
        self::assertSame(100 * $assigned, $portfolio->quantity(Contract::STOCK_KEY));
    }

    public function testOptionsWithTimeValueAreNotAssignedEarly(): void
    {
        $market = TradingFixture::market(95);
        $portfolio = new Portfolio(50_000);
        $put = TradingFixture::put(100);
        $portfolio->apply($put, -10, 7.0, 0, FillKind::Trade, 0, $market->state->date);

        self::assertSame([], Settlement::earlyAssignments($portfolio, $market, new Rng(7), 3));
    }

    public function testExercisingALongPutSellsSharesAtTheStrike(): void
    {
        $market = TradingFixture::market(80);
        $portfolio = new Portfolio(50_000);
        $put = TradingFixture::put(100);
        $portfolio->apply(Contract::stock(), 100, 95.0, 0, FillKind::Trade, 0, $market->state->date);
        $portfolio->apply($put, 1, 21.0, 0, FillKind::Trade, 0, $market->state->date);
        $cash = $portfolio->cash;

        [$option, $shares] = Settlement::exercise($portfolio, $put, 1, 3, $market->state->date);

        self::assertSame([], $portfolio->positions);
        self::assertEqualsWithDelta($cash + 100 * 100, $portfolio->cash, 1e-9);
        self::assertEqualsWithDelta(-100 * 21, $option->realizedPnl, 1e-9, 'the put closes at zero');
        self::assertEqualsWithDelta(100 * (100 - 95), $shares->realizedPnl, 1e-9, 'the shares are sold at the strike');
    }
}

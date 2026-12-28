<?php

namespace App\Tests\Trading;

use App\Tests\Support\TradingFixture;
use App\Trading\Commissions;
use App\Trading\Contract;
use App\Trading\FillKind;
use App\Trading\MarginCalculator;
use App\Trading\OrderExecutor;
use App\Trading\OrderLeg;
use App\Trading\Portfolio;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class OrderExecutorTest extends TestCase
{
    public function testBuysAtTheAskAndSellsAtTheBid(): void
    {
        $market = TradingFixture::market();
        $portfolio = new Portfolio(100_000);
        $long = TradingFixture::call(100);
        $short = TradingFixture::call(105);

        $result = OrderExecutor::execute($portfolio, $market, new Commissions(0.65, 0.0), [new OrderLeg($long, 2), new OrderLeg($short, -2)], 0, 1);

        self::assertTrue($result->accepted());
        $longQuote = $market->quote($long);
        $shortQuote = $market->quote($short);
        self::assertLessThan($longQuote->ask, $longQuote->bid);
        self::assertEqualsWithDelta(-200 * $longQuote->ask + 200 * $shortQuote->bid, $result->netCash, 1e-9);
        self::assertEqualsWithDelta(2.6, $result->commission, 1e-9);
        self::assertEqualsWithDelta(100_000 + $result->netCash - 2.6, $portfolio->cash, 1e-9);
        self::assertSame(2, $portfolio->quantity($long->key()));
        self::assertSame(-2, $portfolio->quantity($short->key()));
    }

    public function testDefinedRiskSpreadNeedsLessMarginThanItsMaxLoss(): void
    {
        $market = TradingFixture::market();
        $portfolio = new Portfolio(100_000);
        OrderExecutor::execute($portfolio, $market, new Commissions(0, 0), [new OrderLeg(TradingFixture::put(100), -1), new OrderLeg(TradingFixture::put(95), 1)], 0, 1);

        $requirement = MarginCalculator::requirement($portfolio->positions, $market);
        self::assertGreaterThan(0, $requirement);
        self::assertLessThanOrEqual(500, $requirement);
    }

    public function testRefusesAnOrderThatExceedsBuyingPower(): void
    {
        $market = TradingFixture::market();
        $portfolio = new Portfolio(5_000);

        $result = OrderExecutor::execute($portfolio, $market, new Commissions(0, 0), [new OrderLeg(TradingFixture::put(100), -20)], 0, 1);

        self::assertFalse($result->accepted());
        self::assertStringContainsString('buying power', $result->rejection);
        self::assertSame([], $portfolio->positions);
        self::assertSame(5_000.0, $portfolio->cash);
    }

    public function testAllowsAnOrderThatReducesRiskWhenUnderwater(): void
    {
        $market = TradingFixture::market();
        $portfolio = new Portfolio(1_000);
        $put = TradingFixture::put(100);
        $portfolio->apply($put, -10, $market->quote($put)->mid, 0, FillKind::Trade, 0, $market->state->date);

        $result = OrderExecutor::execute($portfolio, $market, new Commissions(0, 0), [new OrderLeg($put, 5)], 0, 1);

        self::assertTrue($result->accepted());
        self::assertSame(-5, $portfolio->quantity($put->key()));
    }

    public function testMergesLegsOnTheSameContract(): void
    {
        $call = TradingFixture::call(100);
        $legs = OrderExecutor::merge([new OrderLeg($call, 1), new OrderLeg(Contract::stock(), 100), new OrderLeg($call, 2), new OrderLeg(Contract::stock(), -100)]);

        self::assertEquals([new OrderLeg($call, 3)], $legs);
    }

    public function testRefusesLegsThatCancelOut(): void
    {
        $portfolio = new Portfolio(100_000);
        $call = TradingFixture::call(100);

        $result = OrderExecutor::execute($portfolio, TradingFixture::market(), new Commissions(0.65, 0.0), [new OrderLeg($call, 1), new OrderLeg($call, -1)], 0, 1);

        self::assertSame('The legs cancel out: there is nothing to trade.', $result->rejection);
        self::assertSame([], $result->fills);
        self::assertSame(100_000.0, $portfolio->cash);
    }

    public function testRefusesExpiredSeries(): void
    {
        $market = TradingFixture::market(date: '2027-03-01');
        $result = OrderExecutor::preview(new Portfolio(100_000), $market, new Commissions(0, 0), [new OrderLeg(TradingFixture::call(100), 1)]);

        self::assertStringContainsString('expired', $result->rejection);
    }

    #[TestWith(['C|2027-02-19|101.37', 'There is no 101.37 strike for 2027-02-19.'], 'strike between two steps')]
    #[TestWith(['C|2027-02-19|0', 'There is no 0 strike for 2027-02-19.'], 'strike 0')]
    #[TestWith(['P|2027-02-21|100', 'There is no 2027-02-21 expiry.'], 'a Sunday')]
    #[TestWith(['P|2090-01-06|100', 'There is no 2090-01-06 expiry.'], 'too far away')]
    public function testRefusesAContractThatIsNotListed(string $contract, string $rejection): void
    {
        $result = OrderExecutor::preview(new Portfolio(100_000), TradingFixture::market(), new Commissions(0, 0), [new OrderLeg(Contract::fromKey($contract), 1)]);

        self::assertSame($rejection, $result->rejection);
        self::assertSame([], $result->fills);
    }

    public function testAHeldStrikeStaysTradableAfterItLeavesTheList(): void
    {
        $market = TradingFixture::market();
        $portfolio = new Portfolio(100_000);
        // Listed when the stock was below $60, where strikes are $1 apart.
        $portfolio->apply(TradingFixture::put(101), -1, 5.0, 0, FillKind::Trade, 0, $market->state->date);

        foreach ([new OrderLeg(TradingFixture::put(101), 1), new OrderLeg(TradingFixture::call(101), 1)] as $leg) {
            self::assertNull(OrderExecutor::preview($portfolio, $market, new Commissions(0, 0), [$leg])->rejection, 'the chain shows both options of a held strike');
        }
        self::assertNotNull(OrderExecutor::preview($portfolio, $market, new Commissions(0, 0), [new OrderLeg(TradingFixture::call(101, '2027-03-19'), 1)])->rejection, 'another expiry');
    }

    public function testMidSpreadTradesAtModelPrice(): void
    {
        $market = TradingFixture::market(spreadFactor: 0.0);
        $quote = $market->quote(TradingFixture::call(100));

        self::assertSame($quote->bid, $quote->ask);
        self::assertEqualsWithDelta($quote->mid, $quote->ask, 1e-4);
    }
}

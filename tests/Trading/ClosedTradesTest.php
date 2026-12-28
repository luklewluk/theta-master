<?php

namespace App\Tests\Trading;

use App\Tests\Support\TradingFixture;
use App\Trading\ClosedTrades;
use App\Trading\Contract;
use App\Trading\FillKind;
use App\Trading\Portfolio;
use App\Trading\Settlement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClosedTradesTest extends TestCase
{
    private const float CASH = 100_000;

    /**
     * @param list<array{int|FillKind, Contract, int, 3?: float, 4?: float}> $steps    order number, contract, quantity, price and commission,
     *                                                                                or how the option ends, contract and number of contracts
     * @param list<float>                                                    $expected P&L of the closed trades, in the order they were opened
     */
    #[DataProvider('games')]
    public function testCountsWholeTrades(array $steps, array $expected): void
    {
        $portfolio = new Portfolio(self::CASH);
        $date = TradingFixture::market()->state->date;
        foreach ($steps as $step) {
            [$how, $contract, $quantity] = $step;
            if (\is_int($how)) {
                $portfolio->apply($contract, $quantity, $step[3], $step[4] ?? 0.0, FillKind::Trade, 0, $date, $how);
            } elseif (FillKind::Expiration === $how) {
                $portfolio->apply($contract, -$portfolio->quantity($contract->key()), 0.0, 0.0, $how, 0, $date);
            } else {
                self::assertSame($how, Settlement::exercise($portfolio, $contract, $quantity, 0, $date)[0]->kind);
            }
        }

        $pnl = ClosedTrades::pnl($portfolio->fills);

        self::assertCount(\count($expected), $pnl);
        foreach ($expected as $i => $amount) {
            self::assertEqualsWithDelta($amount, $pnl[$i], 1e-6);
        }
        if ([] === $portfolio->positions) {
            self::assertEqualsWithDelta($portfolio->cash - self::CASH, array_sum($pnl), 1e-6, 'the trades add up to the change in cash');
        }
    }

    /**
     * @return iterable<string, array{list<array{int|FillKind, Contract, int, 3?: float, 4?: float}>, list<float>}>
     */
    public static function games(): iterable
    {
        $stock = Contract::stock();
        $put = TradingFixture::put(100);
        $call = TradingFixture::call(100);

        yield 'an assigned put is open while the shares are held' => [
            [[1, $put, -1, 3.0], [FillKind::Assignment, $put, 1]],
            [],
        ];
        yield 'an assigned put, shares sold at 90' => [
            [[1, $put, -1, 3.0], [FillKind::Assignment, $put, 1], [2, $stock, -100, 90.0]],
            [300 - 1000],
        ];
        yield 'an iron condor that expires worthless is one trade' => [
            [
                [1, TradingFixture::put(80), 1, 0.4], [1, TradingFixture::put(85), -1, 1.0], [1, TradingFixture::call(115), -1, 1.1], [1, TradingFixture::call(120), 1, 0.5],
                [FillKind::Expiration, TradingFixture::put(80), 1], [FillKind::Expiration, TradingFixture::put(85), 1],
                [FillKind::Expiration, TradingFixture::call(115), 1], [FillKind::Expiration, TradingFixture::call(120), 1],
            ],
            [120],
        ];
        yield 'a put spread at its max loss' => [
            [[1, $put, -1, 3.0], [1, TradingFixture::put(95), 1, 1.0], [FillKind::Exercise, TradingFixture::put(95), 1], [FillKind::Assignment, $put, 1]],
            [200 - 500],
        ];
        yield 'an exercised call, shares sold at 111' => [
            [[1, $call, 1, 4.0], [FillKind::Exercise, $call, 1], [2, $stock, -100, 111.0]],
            [1100 - 400],
        ];
        yield 'one of two puts bought back' => [
            [[1, $put, -2, 3.0], [2, $put, 1, 1.0]],
            [],
        ];
        yield 'the wheel: the shares belong to the put, the call is its own trade' => [
            [[1, $put, -1, 3.0], [FillKind::Assignment, $put, 1], [2, TradingFixture::call(105), -1, 2.0], [FillKind::Assignment, TradingFixture::call(105), 1]],
            [300 + 500, 200],
        ];
        yield 'a roll ends one trade and opens another' => [
            [[1, $put, -1, 3.0], [2, $put, 1, 5.0], [2, TradingFixture::put(95), -1, 6.0], [FillKind::Expiration, TradingFixture::put(95), 1]],
            [-200, 600],
        ];
        yield 'one of two puts assigned early' => [
            [[1, $put, -2, 3.0], [FillKind::Assignment, $put, 1], [2, $stock, -100, 98.0], [FillKind::Expiration, $put, 1]],
            [600 - 200],
        ];
        yield 'commissions turn a small profit into a loss' => [
            [[1, $put, -1, 0.10, 0.65], [2, $put, 1, 0.09, 0.65]],
            [1 - 1.3],
        ];
        yield 'the oldest contracts are closed first' => [
            [[1, $put, -1, 2.0], [2, $put, -1, 4.0], [3, $put, 1, 3.0]],
            [-100],
        ];
        yield 'an order that closes one trade and opens the opposite one' => [
            [[1, $stock, 100, 100.0, 2.0], [2, $stock, -200, 110.0, 4.0], [3, $stock, 100, 105.0, 2.0]],
            [1000 - 4, 500 - 4],
        ];
    }
}

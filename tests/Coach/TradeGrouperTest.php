<?php

namespace App\Tests\Coach;

use App\Coach\TradeGrouper;
use App\Pricing\OptionRight;
use App\Trading\Contract;
use App\Tests\Support\CoachFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TradeGrouperTest extends TestCase
{
    public function testAStrangleIsOneUndefinedRiskTrade(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 85, 45), -1);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 115, 45), -1);

        $trades = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertCount(1, $trades);
        self::assertSame('Short strangle', $trades[0]->label);
        self::assertTrue($trades[0]->undefinedRisk);
        self::assertTrue($trades[0]->isCredit());
        self::assertNull($trades[0]->maxLoss);
    }

    public function testSharesAndAShortCallMakeACoveredCall(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, Contract::stock(), 100, 100.0);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 110, 45), -1);

        $trades = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertCount(1, $trades);
        self::assertSame('Covered call', $trades[0]->label);
        self::assertFalse($trades[0]->undefinedRisk);
        self::assertTrue($trades[0]->isCredit(), 'the credit is the call premium');
    }

    public function testAShortFrontCallWithALongBackCallIsACalendar(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 100, 30), -1);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 100, 90), 1);

        $trades = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertCount(1, $trades);
        self::assertSame('Call calendar', $trades[0]->label);
        self::assertTrue($trades[0]->timeSpread);
        self::assertFalse($trades[0]->undefinedRisk);
        self::assertFalse($trades[0]->isCredit());
        self::assertEqualsWithDelta(-$trades[0]->openCash, $trades[0]->maxLoss, 1e-6);
    }

    /**
     * @param list<array{OptionRight, float, int, int, float}> $legs right, strike, days to expiry, quantity and price
     */
    #[DataProvider('timeSpreads')]
    public function testATimeSpreadCountsItsLaterOptionsAtIntrinsicValue(array $legs, string $label, float $openCash, float $maxLoss): void
    {
        $game = CoachFixture::game();
        foreach ($legs as [$right, $strike, $days, $quantity, $price]) {
            CoachFixture::open($game, CoachFixture::option($game, $right, $strike, $days), $quantity, $price);
        }

        $trades = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertCount(1, $trades);
        self::assertSame($label, $trades[0]->label);
        self::assertEqualsWithDelta($openCash, $trades[0]->openCash, 1e-6);
        self::assertEqualsWithDelta($maxLoss, $trades[0]->maxLoss, 1e-6);
    }

    /**
     * @return iterable<string, array{list<array{OptionRight, float, int, int, float}>, string, float, float}>
     */
    public static function timeSpreads(): iterable
    {
        $put = OptionRight::Put;
        $call = OptionRight::Call;

        yield 'credit: the width minus the credit' => [
            [[$put, 95, 45, -1, 3.0], [$call, 105, 45, -1, 3.0], [$put, 85, 75, 1, 1.5], [$call, 115, 75, 1, 1.5]],
            'Double diagonal', 300, 1000 - 300,
        ];
        yield 'debit: the width plus the debit' => [
            [[$put, 95, 45, -1, 3.0], [$call, 105, 45, -1, 3.0], [$put, 85, 75, 1, 3.5], [$call, 115, 75, 1, 3.5]],
            'Double diagonal', -100, 1000 + 100,
        ];
        yield 'five contracts' => [
            [[$put, 95, 45, -5, 3.0], [$call, 105, 45, -5, 3.0], [$put, 85, 75, 5, 1.5], [$call, 115, 75, 5, 1.5]],
            'Double diagonal', 1500, 5 * 700,
        ];
        yield 'one side, the long call further out' => [
            [[$call, 105, 45, -1, 3.0], [$call, 115, 75, 1, 1.5]],
            'Call diagonal', 150, 1000 - 150,
        ];
        yield 'one side, the long put further out' => [
            [[$put, 95, 45, -1, 3.0], [$put, 85, 75, 1, 1.5]],
            'Put diagonal', 150, 1000 - 150,
        ];
        yield 'one side, the long call closer: only the debit' => [
            [[$call, 105, 45, -1, 2.0], [$call, 100, 75, 1, 5.0]],
            'Call diagonal', -300, 300,
        ];
        yield 'the longs are always worth the $10 between their strikes' => [
            [[$put, 90, 45, -1, 1.0], [$call, 110, 45, -1, 1.0], [$put, 105, 75, 1, 8.0], [$call, 95, 75, 1, 8.0]],
            'Double diagonal', -1400, 1400 - 1000,
        ];
        yield 'two longs for one short: worst at the long strike' => [
            [[$call, 100, 45, -1, 4.0], [$call, 110, 75, 2, 3.0]],
            'Call diagonal', -200, 1000 + 200,
        ];
    }

    public function testShortsCoveredByLongsInTwoLaterExpiriesAreOneTrade(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 105, 30), -2, 3.0);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 115, 60), 1, 1.5);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 115, 90), 1, 1.8);

        $trades = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertCount(1, $trades);
        self::assertSame('Call diagonal', $trades[0]->label);
        self::assertFalse($trades[0]->undefinedRisk);
        self::assertEqualsWithDelta(2 * 1000 - 270, $trades[0]->maxLoss, 1e-6);
    }

    public function testALongerExpiryThatIsNotNeededStaysItsOwnTrade(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 105, 30), -1);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 115, 60), 1);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 115, 90), 1);

        $trades = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertSame(['Call diagonal', 'Long call'], array_map(static fn ($trade): string => $trade->label, $trades));
    }

    public function testALongOptionDoesNotCoverAShortOneThatExpiresLater(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 100, 30), -1, 3.5);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 85, 30), 1, 0.5);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 100, 75), 1, 5.5);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 90, 75), -1, 2.0);

        [$trade] = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertTrue($trade->undefinedRisk, 'the short put is naked once the long put expires');
        self::assertNull($trade->maxLoss);
    }

    public function testTheMaxLossOfShortsInTwoExpiriesIsUnknown(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 105, 30), -1, 2.0);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 115, 60), 1, 1.5);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 90, 60), -1, 2.0);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 85, 60), 1, 1.0);

        $trades = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertCount(1, $trades);
        self::assertFalse($trades[0]->undefinedRisk);
        self::assertNull($trades[0]->maxLoss, 'the call can lose $10 a share in the first month and the put $5 in the second');
    }

    public function testAShortCallOverAPutSpreadIsAReverseJadeLizard(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 110, 45), -1);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 90, 45), -1);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 87.5, 45), 1);

        [$trade] = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertSame('Reverse jade lizard', $trade->label);
        self::assertTrue($trade->undefinedRisk);
    }

    public function testAOneByTwoPutSpreadIsARatioSpread(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 95, 45), 1, 2.00);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 90, 45), -2, 1.20);

        [$trade] = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertSame('Put ratio spread', $trade->label);
        self::assertTrue($trade->undefinedRisk);
        self::assertEqualsWithDelta(40.0, $trade->openCash, 1e-6);
        self::assertEqualsWithDelta(500 + 40, $trade->maxProfit, 1e-6, 'the width plus the credit, at the short strike');
    }

    public function testMoreLongPutsThanShortsIsABackspread(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 95, 45), -1, 2.00);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 90, 45), 2, 1.20);

        [$trade] = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertSame('Put backspread', $trade->label);
        self::assertFalse($trade->undefinedRisk);
        self::assertEqualsWithDelta(500 + 40, $trade->maxLoss, 1e-6);
    }

    public function testAShortPutAboveAShortCallIsAnInvertedStrangle(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 105, 45), -1, 7.00);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 100, 45), -1, 3.00);

        [$trade] = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertSame('Inverted strangle', $trade->label);
        self::assertEqualsWithDelta(1000.0, $trade->openCash, 1e-6);
        self::assertEqualsWithDelta(1000 - 500, $trade->maxProfit, 1e-6, 'the credit minus the width');
    }

    public function testAButterflyWithUnequalWingsIsABrokenWingButterfly(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 97.5, 45), 1, 3.40);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 95, 45), -2, 2.60);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 90, 45), 1, 1.30);

        [$trade] = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertSame('Put broken wing butterfly', $trade->label);
        self::assertFalse($trade->undefinedRisk);
        self::assertEqualsWithDelta(50.0, $trade->openCash, 1e-6);
        self::assertEqualsWithDelta(250 + 50, $trade->maxProfit, 1e-6, 'the near wing plus the credit, at the short strike');
        self::assertEqualsWithDelta(500 - 250 - 50, $trade->maxLoss, 1e-6);

        $even = CoachFixture::game();
        foreach ([[97.5, 1], [95, -2], [92.5, 1]] as [$strike, $quantity]) {
            CoachFixture::open($even, CoachFixture::option($even, OptionRight::Put, $strike, 45), $quantity);
        }
        self::assertSame('Put butterfly', TradeGrouper::group(CoachFixture::views($even), $even->snapshot())[0]->label);
    }

    public function testSharesWithAShortCallAndPutAreACoveredStrangle(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, Contract::stock(), 200, 100.0);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 110, 45), -2);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 90, 45), -2);

        $trades = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertCount(1, $trades);
        self::assertSame('Covered strangle', $trades[0]->label);
        self::assertTrue($trades[0]->undefinedRisk, 'the put is not covered');
    }

    public function testAnIronCondorRisksTheWidthMinusTheCredit(): void
    {
        $game = CoachFixture::game();
        $legs = [[OptionRight::Put, 80, 1, 0.40], [OptionRight::Put, 85, -1, 1.00], [OptionRight::Call, 115, -1, 1.10], [OptionRight::Call, 120, 1, 0.50]];
        foreach ($legs as [$right, $strike, $quantity, $price]) {
            CoachFixture::open($game, CoachFixture::option($game, $right, $strike, 45), $quantity, $price);
        }

        [$trade] = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertSame('Iron condor', $trade->label);
        self::assertEqualsWithDelta(120.0, $trade->openCash, 1e-6);
        self::assertEqualsWithDelta(500 - 120, $trade->maxLoss, 1e-6);
    }

    public function testSharesWithoutOptionsAreTheirOwnTrade(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, Contract::stock(), 200, 95.0);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 90, 45), -1);

        $trades = TradeGrouper::group(CoachFixture::views($game), $game->snapshot());

        self::assertSame(['Short put', 'Shares'], array_map(static fn ($trade): string => $trade->label, $trades));
    }
}

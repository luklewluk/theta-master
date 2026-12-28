<?php

namespace App\Tests\Coach;

use App\Coach\Advice;
use App\Coach\Coach;
use App\Coach\CoachReport;
use App\Coach\Flag;
use App\Coach\Stance;
use App\Coach\StrikeFinder;
use App\Coach\Suggestion;
use App\Coach\TradeGrouper;
use App\Game\Direction;
use App\Game\Game;
use App\Game\TradingGoal;
use App\Market\EarningsEvent;
use App\Market\TradingCalendar;
use App\Pricing\AmericanPricer;
use App\Pricing\OptionRight;
use App\Tests\Support\CoachFixture;
use App\Tests\Support\MarketFixture;
use App\Trading\Contract;
use App\Trading\MarginCalculator;
use App\Trading\Position;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CoachTest extends TestCase
{
    public function testAnUntestedShortPutOnTrackIsGreen(): void
    {
        $game = CoachFixture::game();
        $this->sellAtProfit($game, $this->putAtDelta($game, 0.16, 45), 1, 0.10);

        $trade = $this->review($game)->items[1];

        self::assertSame(Flag::Green, $trade->flag);
        self::assertStringStartsWith('+10% of the max profit so far, ', $trade->reasons[0]);
        self::assertSame([], $trade->suggestions);
    }

    public function testHalfTheProfitSuggestsClosing(): void
    {
        $game = CoachFixture::game();
        $put = $this->putAtDelta($game, 0.16, 45);
        $this->sellAtProfit($game, $put, 1, 0.55);

        $trade = $this->review($game)->items[1];

        self::assertSame(Flag::Yellow, $trade->flag);
        self::assertSame([['contract' => $put->key(), 'quantity' => 1]], $this->stance($trade, Stance::Neutral)->legs);
        $reopen = $this->stance($trade, Stance::Aggressive)->legs;
        self::assertSame(['contract' => $put->key(), 'quantity' => 1], $reopen[0]);
        self::assertSame(-1, $reopen[1]['quantity']);
        self::assertEquals(StrikeFinder::expiryNear($game->snapshot(), Coach::ENTRY_DTE), Contract::fromKey($reopen[1]['contract'])->expiry);
    }

    public function testAnAcquirersStrangleReopensItsCallAtTheIncomeDelta(): void
    {
        $game = CoachFixture::game(TradingGoal::Acquire, Direction::Bearish);
        $put = $this->putAtDelta($game, 0.30, 30);
        $call = $this->callAtDelta($game, Coach::ACQUIRE_CALL_DELTA, 30);
        $this->sellAtProfit($game, $put, 1, 0.55);
        $this->sellAtProfit($game, $call, 1, 0.55);

        $reopen = $this->stance($this->review($game)->items[1], Stance::Aggressive);

        self::assertStringContainsString('the put at 0.30Δ and the call at 0.16Δ', $reopen->text);
        $entry = StrikeFinder::expiryNear($game->snapshot(), Coach::ENTRY_DTE);
        self::assertContains(['contract' => Contract::option(OptionRight::Put, StrikeFinder::byDelta($game->snapshot(), OptionRight::Put, $entry, 0.30), $entry)->key(), 'quantity' => -1], $reopen->legs);
        self::assertContains(['contract' => Contract::option(OptionRight::Call, StrikeFinder::byDelta($game->snapshot(), OptionRight::Call, $entry, Coach::ACQUIRE_CALL_DELTA), $entry)->key(), 'quantity' => -1], $reopen->legs);
    }

    public function testAnAcquirersRecenterMovesTheUntestedCallToTheIncomeDelta(): void
    {
        $game = CoachFixture::game(TradingGoal::Acquire, Direction::Bearish);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 105, 15), -1);
        CoachFixture::open($game, $this->callAtDelta($game, Coach::ACQUIRE_CALL_DELTA, 15), -1);

        $recenter = $this->suggestion($this->review($game)->items[1], 'Roll out to');

        self::assertNotNull($recenter);
        self::assertStringEndsWith('move the untested side to 0.16Δ', $recenter->text);
        $entry = StrikeFinder::expiryNear($game->snapshot(), Coach::ENTRY_DTE);
        self::assertContains(['contract' => Contract::option(OptionRight::Call, StrikeFinder::byDelta($game->snapshot(), OptionRight::Call, $entry, Coach::ACQUIRE_CALL_DELTA), $entry)->key(), 'quantity' => -1], $recenter->legs);
    }

    public function testATestedPutInside21DaysIsRedAndRollsForACredit(): void
    {
        $game = CoachFixture::game();
        $put = CoachFixture::option($game, OptionRight::Put, 105, 15);
        CoachFixture::open($game, $put, -1);

        $trade = $this->review($game)->items[1];
        $roll = $this->stance($trade, Stance::Neutral);

        self::assertSame(Flag::Red, $trade->flag);
        self::assertGreaterThan(0, $roll->netPrice);
        self::assertSame($put->key(), $roll->legs[0]['contract']);
        self::assertGreaterThan($put->expiry, Contract::fromKey($roll->legs[1]['contract'])->expiry);
        self::assertSame('Close', $this->stance($trade, Stance::Defensive)->text);
    }

    public function testNoRollIsOfferedWithoutACredit(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 150, 15), -1, 52.0);

        $trade = $this->review($game)->items[1];

        self::assertSame(Flag::Red, $trade->flag);
        self::assertSame([Stance::Defensive], array_map(static fn (Suggestion $s): Stance => $s->stance, $trade->suggestions));
    }

    public function testAssignmentIsWelcomeWhenTheGoalIsTheStock(): void
    {
        $income = CoachFixture::game();
        $acquire = CoachFixture::game(TradingGoal::Acquire);
        foreach ([$income, $acquire] as $game) {
            CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 105, 4), -1);
        }

        self::assertSame(Flag::Red, $this->review($income)->items[1]->flag);
        $trade = $this->review($acquire)->items[1];
        self::assertSame(Flag::Yellow, $trade->flag);
        self::assertStringContainsString('you would buy 100 shares at $105, as planned', $trade->reasons[0]);
    }

    public function testATestedStrangleRollsTheUntestedSideCloser(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, $this->putAtDelta($game, 0.16, 30), -1);
        $call = Contract::option(OptionRight::Call, StrikeFinder::byDelta($game->snapshot(), OptionRight::Call, CoachFixture::expiry($game, 30), 0.45), CoachFixture::expiry($game, 30));
        CoachFixture::open($game, $call, -1);

        $trade = $this->review($game)->items[1];

        self::assertSame(Flag::Yellow, $trade->flag);
        self::assertStringStartsWith('Roll the untested put up', $this->stance($trade, Stance::Aggressive)->text);
        self::assertSame('Close the tested side', $this->stance($trade, Stance::Defensive)->text);
    }

    public function testAStrangleTestedInTheMoneyRollsToAStraddle(): void
    {
        $game = CoachFixture::game();
        $put = $this->putAtDelta($game, 0.16, 45);
        CoachFixture::open($game, $put, -1);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 95, 45), -1);

        $straddle = $this->suggestion($this->review($game)->items[1], 'Roll the untested put up to $95');

        self::assertNotNull($straddle);
        self::assertSame(Stance::Aggressive, $straddle->stance);
        self::assertStringContainsString('straddle', $straddle->text);
        self::assertSame([['contract' => $put->key(), 'quantity' => 1], ['contract' => CoachFixture::option($game, OptionRight::Put, 95, 45)->key(), 'quantity' => -1]], $straddle->legs);
    }

    public function testAndInvertsItWhenTheCreditCoversTheWidth(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, $this->putAtDelta($game, 0.16, 45), -1);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 95, 45), -1, 6.00);

        $invert = $this->suggestion($this->review($game)->items[1], 'Invert');

        self::assertNotNull($invert);
        self::assertSame(Stance::Aggressive, $invert->stance);
        $new = Contract::fromKey($invert->legs[1]['contract']);
        self::assertGreaterThan(95.0, $new->strike);
        self::assertGreaterThanOrEqual(($new->strike - 95) * 100, 600 + $game->snapshot()->quote($new)->bid * 100, 'the credit covers the width');

        $deep = CoachFixture::game();
        CoachFixture::open($deep, $this->putAtDelta($deep, 0.16, 45), -1);
        CoachFixture::open($deep, CoachFixture::option($deep, OptionRight::Call, 90, 45), -1, 0.10);
        self::assertNull($this->suggestion($this->review($deep)->items[1], 'Invert'), 'a 0.10 credit cannot cover any inversion of a deep call');
    }

    public function testABigLossStillOffersTheStraddleRoll(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, $this->putAtDelta($game, 0.16, 45), -1, 1.00);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 95, 45), -1, 1.10);

        $trade = $this->review($game)->items[1];

        self::assertSame(Flag::Red, $trade->flag);
        self::assertStringStartsWith('The loss is', $trade->reasons[0]);
        self::assertNotNull($this->suggestion($trade, 'Roll the untested put up to $95'));
    }

    public function testAnInvertedStrangleBetweenItsStrikesHolds(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 102.5, 45), -1, 6.00);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 97.5, 45), -1, 6.00);

        $trade = $this->review($game)->items[1];

        self::assertStringStartsWith('Inverted strangle', $trade->title);
        self::assertSame('Hold: time is still on your side', $this->stance($trade, Stance::Aggressive)->text);
        self::assertStringContainsString('of the max profit)', $trade->metrics['P&L']);
    }

    public function testAnInvertedStrangleThatCannotCoverItsWidthIsRed(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 102.5, 45), -1, 2.00);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 97.5, 45), -1, 2.00);

        $trade = $this->review($game)->items[1];

        self::assertSame(Flag::Red, $trade->flag);
        self::assertStringContainsString('expiry locks in a loss of $100', implode(' ', $trade->reasons));
    }

    public function testSharesWithoutACallDependOnTheGoal(): void
    {
        $income = CoachFixture::game();
        $acquire = CoachFixture::game(TradingGoal::Acquire, Direction::Bullish);
        foreach ([$income, $acquire] as $game) {
            CoachFixture::open($game, Contract::stock(), 200, 100.0);
        }

        $sell = $this->review($income)->items[1];
        self::assertSame(Flag::Yellow, $sell->flag);
        $call = $this->stance($sell, Stance::Neutral)->legs[0];
        self::assertSame(-2, $call['quantity']);
        self::assertGreaterThanOrEqual(100.0, Contract::fromKey($call['contract'])->strike, 'never below the cost basis');
        self::assertSame(Flag::Green, $this->review($acquire)->items[1]->flag);
    }

    public function testBuyingPowerUsageAboveTheLimit(): void
    {
        $game = CoachFixture::game(ivRank: 0.4);

        self::assertSame(Flag::Green, $this->review($game, margin: 30_000)->items[0]->flag);
        self::assertSame(Flag::Yellow, $this->review($game, margin: 40_000)->items[0]->flag);
        self::assertSame(Flag::Red, $this->review($game, margin: 55_000)->items[0]->flag);
    }

    public function testAShortPutIsNotDeltaNeutral(): void
    {
        $neutral = CoachFixture::game();
        $bullish = CoachFixture::game(direction: Direction::Bullish);
        foreach ([$neutral, $bullish] as $game) {
            CoachFixture::open($game, $this->putAtDelta($game, 0.16, 45), -10);
        }

        $portfolio = $this->review($neutral)->items[0];
        self::assertSame(Flag::Yellow, $portfolio->flag);
        self::assertStringContainsString('outside the neutral band', $portfolio->reasons[0]);
        self::assertSame('Sell', explode(' ', $this->stance($portfolio, Stance::Neutral)->text)[0], 'sell shares to cut the long delta');
        self::assertSame(Flag::Green, $this->review($bullish)->items[0]->flag);
    }

    public function testIdeasFollowTheDirection(): void
    {
        $neutral = $this->ideas(CoachFixture::game());
        $strangle = $this->stance($neutral, Stance::Aggressive)->legs;
        self::assertSame(['P', 'C'], array_map(static fn (array $leg): string => Contract::fromKey($leg['contract'])->right->value, $strangle));
        self::assertEqualsWithDelta(0.0, $this->delta(CoachFixture::game(), $strangle) / \count($strangle), 0.06, 'two-sided: net delta near zero');

        foreach ($this->ideas(CoachFixture::game(direction: Direction::Bullish))->suggestions as $suggestion) {
            self::assertSame(['P'], $this->rights($suggestion));
        }
        foreach ($this->ideas(CoachFixture::game(direction: Direction::Bearish))->suggestions as $suggestion) {
            self::assertContains('C', $this->rights($suggestion), 'every bearish idea sells a call: '.$suggestion->text);
        }

        $buy = $this->stance($this->ideas(CoachFixture::game(TradingGoal::Acquire, Direction::Bullish)), Stance::Neutral);
        $buyLower = $this->stance($this->ideas(CoachFixture::game(TradingGoal::Acquire, Direction::Bearish)), Stance::Neutral);
        self::assertSame(['P'], $this->rights($buyLower));
        self::assertLessThan(Contract::fromKey($buy->legs[0]['contract'])->strike, Contract::fromKey($buyLower->legs[0]['contract'])->strike);
        self::assertStringContainsString('cash-secured put', $buy->text);
    }

    public function testBuyingTheStockCheaperSellsACallUnlessBullish(): void
    {
        foreach ([Direction::Bearish, Direction::Neutral] as $direction) {
            $ideas = $this->ideas(CoachFixture::game(TradingGoal::Acquire, $direction));

            $strangle = $this->legs($this->stance($ideas, Stance::Aggressive));
            self::assertSame(['P-', 'C-'], array_map(static fn (array $leg): string => $leg[0]->right->value.($leg[1] < 0 ? '-' : '+'), $strangle), $direction->value);
            self::assertLessThan($strangle[1][0]->strike, $strangle[0][0]->strike);

            $lizard = $this->stance($ideas, Stance::Defensive);
            $legs = $this->legs($lizard);
            self::assertSame(['P-', 'C-', 'C+'], array_map(static fn (array $leg): string => $leg[0]->right->value.($leg[1] < 0 ? '-' : '+'), $legs), $lizard->text);
            self::assertGreaterThan($legs[1][0]->strike, $legs[2][0]->strike);
            self::assertGreaterThanOrEqual(0.0, $this->payoff($lizard, 2 * $legs[2][0]->strike), 'no loss in a rally');
        }

        $bullish = $this->ideas(CoachFixture::game(TradingGoal::Acquire, Direction::Bullish));
        self::assertSame(['P'], $this->rights($this->stance($bullish, Stance::Aggressive)));
        $defensive = $this->stance($bullish, Stance::Defensive);
        self::assertCount(1, $defensive->legs);
        self::assertSame(['P'], $this->rights($defensive));
        self::assertStringContainsString('half size', $defensive->text);
    }

    public function testABearishIncomePlanAlsoGetsAReverseJadeLizard(): void
    {
        $ideas = $this->ideas(CoachFixture::game(direction: Direction::Bearish));
        $lizards = array_values(array_filter($ideas->suggestions, static fn (Suggestion $s): bool => str_contains($s->text, 'reverse jade lizard')));
        self::assertCount(1, $lizards, 'one reverse jade lizard among: '.implode(' / ', array_map(static fn (Suggestion $s): string => $s->text, $ideas->suggestions)));
        $legs = $this->legs($lizards[0]);

        self::assertSame(['C-', 'P-', 'P+'], array_map(static fn (array $leg): string => $leg[0]->right->value.($leg[1] < 0 ? '-' : '+'), $legs));
        self::assertLessThan($legs[1][0]->strike, $legs[2][0]->strike);
        self::assertGreaterThanOrEqual(0.0, $this->payoff($lizards[0], 0.0), 'no loss in a crash');
        self::assertCount(5, $ideas->suggestions, 'the other ideas stay');
    }

    public function testBuyingTheStockCheaperAlsoOffersAPutRatioSpread(): void
    {
        foreach ([Direction::Bearish, Direction::Neutral] as $direction) {
            $ideas = $this->ideas(CoachFixture::game(TradingGoal::Acquire, $direction));
            $ratio = $this->ratio($ideas);
            self::assertNotNull($ratio, $direction->value.': '.implode(' / ', array_map(static fn (Suggestion $s): string => $s->text, $ideas->suggestions)));
            [[$short, $shorts], [$long, $longs]] = $this->legs($ratio);

            self::assertSame(Stance::Neutral, $ratio->stance);
            self::assertSame(-2 * $longs, $shorts);
            self::assertLessThan($long->strike, $short->strike);
            self::assertGreaterThan(0.0, $ratio->netPrice, 'it opens for a credit, so a rally loses nothing');
        }

        self::assertNull($this->ratio($this->ideas(CoachFixture::game(TradingGoal::Acquire, Direction::Bullish))));
    }

    public function testARatioSpreadTakesProfitOnItsMaxProfit(): void
    {
        $game = CoachFixture::game();
        $close = $this->closeCash($game);
        // Credit = P&L − close cash, so the P&L sits above half the credit but below a quarter of the max profit (width + credit).
        $this->openRatio($game, (-$close + (500 - $close) / 3) / 2);
        $trade = $this->review($game)->items[1];
        self::assertStringNotContainsString('take it', implode(' ', $trade->reasons));
        self::assertStringContainsString('of the max profit)', $trade->metrics['P&L']);

        $game = CoachFixture::game();
        $this->openRatio($game, (500 - $close) / 3 + 20);
        self::assertStringContainsString('take it', implode(' ', $this->review($game)->items[1]->reasons));
    }

    public function testAnAssignedRatioSpreadBuysTheNetShares(): void
    {
        $game = CoachFixture::game(TradingGoal::Acquire);
        $long = CoachFixture::option($game, OptionRight::Put, 110, 4);
        CoachFixture::open($game, $long, 1, 10.00);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 105, 4), -2, 5.50);

        $trade = $this->review($game)->items[1];

        self::assertStringContainsString('you would buy 100 shares at $105, as planned', $trade->reasons[0]);
        self::assertContains($long->key(), array_column($this->stance($trade, Stance::Aggressive)->legs, 'contract'), 'the roll keeps the long put');
    }

    public function testARatioSpreadBuysOneWingBeforeEarnings(): void
    {
        $earnings = TradingCalendar::addTradingDays(TradingCalendar::date('2027-01-04'), 10);
        $game = CoachFixture::game(state: MarketFixture::state(earnings: new EarningsEvent($earnings, 0.05)));
        $this->openRatio($game, 0.0);

        $wings = null;
        foreach ($this->review($game)->items[1]->suggestions as $suggestion) {
            $wings = str_starts_with($suggestion->text, 'Buy wings') ? $suggestion : $wings;
        }

        self::assertNotNull($wings);
        self::assertCount(1, $wings->legs);
        self::assertSame(1, $wings->legs[0]['quantity']);
        self::assertLessThan(90.0, Contract::fromKey($wings->legs[0]['contract'])->strike);
    }

    public function testAHighIvNeutralPlanAlsoOffersAStraddleAndAnIronFly(): void
    {
        $ideas = $this->ideas(CoachFixture::game(ivRank: 0.6));

        $straddle = $this->withText($ideas, 'short straddle');
        self::assertNotNull($straddle);
        self::assertSame(Stance::Aggressive, $straddle->stance);
        [[$put], [$call]] = $this->legs($straddle);
        self::assertSame([OptionRight::Put, OptionRight::Call], [$put->right, $call->right]);
        self::assertSame($put->strike, $call->strike);

        $fly = $this->withText($ideas, 'iron butterfly');
        self::assertNotNull($fly);
        self::assertSame(Stance::Neutral, $fly->stance);
        [[$longPut], [$shortPut], [$shortCall], [$longCall]] = $this->legs($fly);
        self::assertSame($shortPut->strike, $shortCall->strike);
        self::assertEqualsWithDelta($shortPut->strike - $longPut->strike, $longCall->strike - $shortCall->strike, 2.5, 'wings at about the credit on both sides');
        self::assertGreaterThan(0.0, $fly->netPrice);

        $calm = $this->ideas(CoachFixture::game(ivRank: 0.4));
        self::assertNull($this->withText($calm, 'short straddle'));
        self::assertNull($this->withText($calm, 'iron butterfly'));
    }

    public function testAFreshStraddleIsNotTested(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 100, 45), -1);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 100, 45), -1);
        $trade = $this->review($game)->items[1];
        self::assertSame(Flag::Green, $trade->flag, implode(' ', $trade->reasons));

        $past = CoachFixture::game();
        CoachFixture::open($past, CoachFixture::option($past, OptionRight::Put, 90, 45), -1, 3.00);
        CoachFixture::open($past, CoachFixture::option($past, OptionRight::Call, 90, 45), -1, 3.00);
        self::assertStringContainsString('90 call is tested', implode(' ', $this->review($past)->items[1]->reasons), 'the stock is past the breakeven of 96');
    }

    public function testADirectionalPlanAlsoOffersABrokenWingButterfly(): void
    {
        foreach ([Direction::Bullish, Direction::Bearish] as $direction) {
            $bwb = $this->withText($this->ideas(CoachFixture::game(TradingGoal::Balanced, $direction)), 'broken wing butterfly');
            self::assertNotNull($bwb, $direction->value);
            self::assertSame(Stance::Defensive, $bwb->stance);
            [[$near, $nearQuantity], [$short, $shortQuantity], [$far, $farQuantity]] = $this->legs($bwb);
            $right = Direction::Bullish === $direction ? OptionRight::Put : OptionRight::Call;
            self::assertSame([$right, $right, $right], [$near->right, $short->right, $far->right]);
            self::assertSame([$nearQuantity, -2 * $nearQuantity, $nearQuantity], [$nearQuantity, $shortQuantity, $farQuantity]);
            self::assertLessThan(abs($far->strike - $short->strike), abs($near->strike - $short->strike), 'the far wing is broken');
            self::assertSame(OptionRight::Put === $right, $near->strike > $short->strike, 'the near wing is towards the money');
            self::assertGreaterThan(0.0, $bwb->netPrice, 'a credit: no risk on the near side');
        }

        self::assertNull($this->withText($this->ideas(CoachFixture::game(TradingGoal::Balanced)), 'broken wing'));
        self::assertNull($this->withText($this->ideas(CoachFixture::game(TradingGoal::Acquire, Direction::Bullish)), 'broken wing'));
    }

    public function testCheapIvDirectionalPlanAlsoOffersADebitSpread(): void
    {
        foreach ([Direction::Bullish, Direction::Bearish] as $direction) {
            $game = CoachFixture::game(direction: $direction, ivRank: 0.1);
            $spread = $this->withText($this->ideas($game), 'debit spread');
            self::assertNotNull($spread, $direction->value);
            self::assertSame(Stance::Aggressive, $spread->stance);
            [[$long, $longs], [$short, $shorts]] = $this->legs($spread);
            $right = Direction::Bullish === $direction ? OptionRight::Call : OptionRight::Put;
            self::assertSame([$right, $right], [$long->right, $short->right]);
            self::assertSame(-$longs, $shorts);
            self::assertEqualsWithDelta(0.50, abs($game->snapshot()->quote($long)->greeks->delta), 0.06);
            self::assertSame(OptionRight::Call === $right, $short->strike > $long->strike);
            self::assertLessThan(0.0, $spread->netPrice, 'a debit');
            self::assertLessThanOrEqual(Coach::DEFINED_SIZE * 100_000, -$spread->netPrice, 'the debit is the risk');
        }

        self::assertNull($this->withText($this->ideas(CoachFixture::game(ivRank: 0.1)), 'debit spread'));
        self::assertNull($this->withText($this->ideas(CoachFixture::game(TradingGoal::Acquire, Direction::Bullish, ivRank: 0.1)), 'debit spread'));
    }

    public function testHeldSharesCanBecomeACoveredStrangle(): void
    {
        $game = CoachFixture::game(TradingGoal::Acquire, Direction::Bullish);
        CoachFixture::open($game, Contract::stock(), 200, 100.0);

        $strangle = $this->suggestion($this->review($game)->items[1], 'Covered strangle');

        self::assertNotNull($strangle);
        self::assertSame(Stance::Aggressive, $strangle->stance);
        [[$call, $calls], [$put, $puts]] = $this->legs($strangle);
        self::assertSame([OptionRight::Call, -2, OptionRight::Put, -2], [$call->right, $calls, $put->right, $puts]);
        self::assertGreaterThanOrEqual(100.0, $call->strike, 'never below the cost basis');
        self::assertLessThan(100.0 + 0.01, $put->strike);

        $short = CoachFixture::game(TradingGoal::Acquire, Direction::Bullish, cash: 30_000);
        CoachFixture::open($short, Contract::stock(), 200, 100.0);
        self::assertSame(-1, $this->legs($this->suggestion($this->review($short)->items[1], 'Covered strangle'))[1][1], 'cash for one more lot only');
    }

    #[TestWith([2.05, 510])]
    #[TestWith([2.00, 500])]
    public function testADoubleDiagonalForADebitIsMeasuredAgainstItsMaxLoss(float $longPrice, int $maxLoss): void
    {
        // $5 between the strikes, shorts at 2.00: the debit is $10 or $0.
        $game = CoachFixture::game(state: MarketFixture::state(spot: 130));
        $pnl = $this->openDoubleDiagonal($game, 2.00, $longPrice);
        self::assertLessThan(-0.5 * $maxLoss, $pnl);

        $trade = $this->review($game)->items[1];

        self::assertSame(Flag::Yellow, $trade->flag);
        self::assertSame(\sprintf('The loss is %d%% of the max loss.', round(-$pnl / $maxLoss * 100)), $trade->reasons[0]);
        self::assertStringEndsWith(\sprintf('(−%d%% of the max loss)', round(-$pnl / $maxLoss * 100)), $trade->metrics['P&L']);
        self::assertSame('$'.$maxLoss, $trade->metrics['Max loss']);
        self::assertCount(4, $this->stance($trade, Stance::Defensive)->legs, 'close the trade');
    }

    public function testAProfitAboveASmallDebitIsNotATarget(): void
    {
        $game = CoachFixture::game(state: MarketFixture::state(vol: 0.5));
        $pnl = $this->openDoubleDiagonal($game, 2.00, 2.05);
        self::assertGreaterThan(10, $pnl, 'more than the whole debit');
        self::assertLessThan(Coach::SHORT_PROFIT_TARGET * 510, $pnl);

        $trade = $this->review($game)->items[1];

        self::assertSame(Flag::Green, $trade->flag);
        self::assertStringStartsWith(\sprintf('+%d%% of the max profit so far, ', round($pnl / $this->doubleDiagonalPeak($game) * 100)), $trade->reasons[0]);
    }

    /** A quarter of the max loss can be more than a wide diagonal ever makes. */
    #[TestWith([11, 45, false, 'The trade made 26% of the max profit: consider taking it.'], 'opened for a debit')]
    #[TestWith([45, 75, true, '26% of the max profit is in: take it and free the buying power.'], 'opened for a credit')]
    public function testADoubleDiagonalTakesProfitAtAQuarterOfItsPeak(int $front, int $back, bool $credit, string $reason): void
    {
        $game = CoachFixture::game(state: MarketFixture::state(vol: 0.5));
        $value = $this->openDoubleDiagonal($game, 0.0, 0.0, $front, $back);
        $peak = $this->doubleDiagonalPeak($game);
        // The opening cash c that solves value + c = 26% of (peak + c).
        $cash = (0.26 * $peak - $value) / 0.74;
        self::assertSame($credit, $cash > 0);
        $game = CoachFixture::game(state: MarketFixture::state(vol: 0.5));
        $this->openDoubleDiagonal($game, 5.00, 5.00 - $cash / 200, $front, $back);

        $trade = $this->review($game)->items[1];

        self::assertContains($reason, $trade->reasons);
        self::assertSame(Flag::Yellow, $trade->flag);
    }

    public function testACreditDiagonalDoesNotTakeProfitOnItsSmallCredit(): void
    {
        $game = CoachFixture::game(state: MarketFixture::state(vol: 0.4));
        // A credit of $10 and a profit of $29: more than the credit, and about a tenth of the peak.
        $pnl = $this->openDoubleDiagonal($game, 2.00, 1.95);
        self::assertGreaterThan(10, $pnl);

        $trade = $this->review($game)->items[1];

        self::assertSame(Flag::Green, $trade->flag);
        self::assertStringStartsWith(\sprintf('+%d%% of the max profit so far, ', round($pnl / $this->doubleDiagonalPeak($game) * 100)), $trade->reasons[0]);
    }

    public function testACalendarIsMeasuredAgainstItsDebit(): void
    {
        $game = CoachFixture::game();
        $front = CoachFixture::option($game, OptionRight::Call, 100, 45);
        $back = CoachFixture::option($game, OptionRight::Call, 100, 75);
        $value = 100 * ($game->snapshot()->quote($back)->bid - $game->snapshot()->quote($front)->ask);
        CoachFixture::open($game, $front, -1, 2.00);
        CoachFixture::open($game, $back, 1, 2.00 + $value / 100 / 1.30);

        $trade = $this->review($game)->items[1];

        self::assertSame(Flag::Yellow, $trade->flag);
        self::assertSame('The trade made 30% of the debit: consider taking it.', $trade->reasons[0]);
    }

    #[TestWith([98, 45, Flag::Green, '−'], 'untested')]
    #[TestWith([88, 45, Flag::Yellow, 'The short 90 put is tested (0.55Δ).'], 'tested')]
    #[TestWith([75, 45, Flag::Red, 'The loss is 5.2× the premium of the short options.'], 'a big loss')]
    #[TestWith([90, 18, Flag::Red, 'The short 90 put is tested (0.48Δ) inside 21 days: gamma risk grows quickly.'], 'tested near expiry')]
    #[TestWith([85, 4, Flag::Red, 'The short 90 put is in the money with 4 days left: assignment and pin risk.'], 'in the money at expiry')]
    public function testAnUncoveredShortPutIsWatchedWhenTheTradeWasOpenedForADebit(int $spot, int $days, Flag $flag, string $reason): void
    {
        // A debit of $50. The short put brought $300.
        $game = CoachFixture::game(state: MarketFixture::state(spot: $spot));
        $put = CoachFixture::option($game, OptionRight::Put, 90, $days);
        CoachFixture::open($game, $put, -1, 3.00);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 105, $days), 1, 3.50);

        $trade = $this->review($game)->items[1];

        self::assertSame('Undefined', $trade->metrics['Max loss']);
        self::assertSame($flag, $trade->flag);
        self::assertStringStartsWith($reason, $trade->reasons[0]);
        if (Flag::Green !== $flag) {
            self::assertCount(2, $this->stance($trade, Stance::Defensive)->legs, 'close the trade');
            $wing = $this->stance($trade, Stance::Neutral)->legs;
            self::assertSame(1, $wing[0]['quantity']);
            self::assertLessThan(90, Contract::fromKey($wing[0]['contract'])->strike);
        }
    }

    public function testTheDecayOfALongCallIsNotTheRiskOfTheShortPut(): void
    {
        $game = CoachFixture::game();
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 90, 45), -1, 1.50);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 105, 45), 1, 7.00);

        $trade = $this->review($game)->items[1];

        self::assertStringStartsWith('−', $trade->metrics['P&L']);
        self::assertSame(Flag::Green, $trade->flag, 'the put is far from the money');
    }

    public function testOnlyTheUncoveredSideIsWatched(): void
    {
        // The later 100 call covers the short one. Nothing covers the later 90 put once the 85 put expires.
        $game = CoachFixture::game(state: MarketFixture::state(spot: 104));
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 100, 30), -1, 3.50);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 85, 30), 1, 0.50);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Call, 100, 75), 1, 5.50);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 90, 75), -1, 2.00);

        $trade = $this->review($game)->items[1];

        self::assertSame('Undefined', $trade->metrics['Max loss']);
        self::assertSame(Flag::Green, $trade->flag, 'the short call is tested, but covered');
    }

    public function testTheGoalDeltaFollowsTheDirection(): void
    {
        $game = CoachFixture::game(TradingGoal::Acquire, Direction::Bearish);
        self::assertSame(0.30, $game->targetDelta());
        self::assertStringContainsString('(0.30Δ)', TradingGoal::Acquire->label(Direction::Bearish));
        self::assertStringContainsString('(0.45Δ)', TradingGoal::Acquire->label(Direction::Neutral));
        $put = $this->stance($this->ideas($game), Stance::Neutral)->legs[0];
        self::assertEqualsWithDelta(0.30, abs($this->delta($game, [$put]) / $put['quantity']), 0.05);

        $game->targetDelta = 0.40;
        self::assertSame(0.40, $game->targetDelta(), 'a typed delta is used as typed');
    }

    public function testIdeasSellAtTheTargetDelta(): void
    {
        $game = CoachFixture::game(direction: Direction::Bullish);
        $preset = $this->stance($this->ideas($game), Stance::Neutral)->legs[0];
        $game->targetDelta = 0.25;
        $custom = $this->stance($this->ideas($game), Stance::Neutral)->legs[0];

        self::assertEqualsWithDelta(0.16, abs($this->delta($game, [$preset]) / $preset['quantity']), 0.05);
        self::assertEqualsWithDelta(0.25, abs($this->delta($game, [$custom]) / $custom['quantity']), 0.05);
    }

    public function testIdeasAreSizedWithinTheCaps(): void
    {
        $game = CoachFixture::game();
        $ideas = $this->ideas($game);
        $market = $game->snapshot();

        $strangle = $this->stance($ideas, Stance::Aggressive);
        $unit = $this->positions($strangle, 1 / abs($strangle->legs[0]['quantity']));
        self::assertLessThanOrEqual(Coach::UNDEFINED_SIZE * 100_000, MarginCalculator::requirement($this->positions($strangle), $market));
        self::assertGreaterThan(Coach::UNDEFINED_SIZE * 100_000, MarginCalculator::requirement($this->positions($strangle, 1 + 1 / abs($strangle->legs[0]['quantity'])), $market), 'one more would break the cap');
        self::assertNotEmpty($unit);

        $condor = $this->stance($ideas, Stance::Neutral);
        $legs = array_map(static fn (array $leg): array => [Contract::fromKey($leg['contract']), $leg['quantity']], $condor->legs);
        self::assertLessThanOrEqual(Coach::DEFINED_SIZE * 100_000, TradeGrouper::maxLoss($legs, $condor->netPrice));
    }

    public function testCheapPremiumSuggestsACalendar(): void
    {
        $game = CoachFixture::game(ivRank: 0.1);
        $ideas = $this->ideas($game);
        $calendar = $this->calendar($ideas);
        [$short, $long] = array_map(static fn (array $leg): Contract => Contract::fromKey($leg['contract']), $calendar->legs);

        self::assertSame(Stance::Neutral, $calendar->stance);
        self::assertSame([OptionRight::Call, OptionRight::Call], [$short->right, $long->right]);
        self::assertSame(100.0, $short->strike, 'at the money');
        self::assertSame($short->strike, $long->strike);
        self::assertLessThan(0, $calendar->legs[0]['quantity']);
        self::assertSame(-$calendar->legs[0]['quantity'], $calendar->legs[1]['quantity']);
        self::assertEquals(CoachFixture::expiry($game, Coach::ENTRY_DTE), $short->expiry);
        self::assertGreaterThanOrEqual(28, TradingCalendar::calendarDays($short->expiry, $long->expiry));
        self::assertLessThan(0, $calendar->netPrice, 'a debit');
        self::assertLessThanOrEqual(Coach::DEFINED_SIZE * 100_000, -$calendar->netPrice, 'the debit is the risk');
        self::assertCount(4, $this->stance($ideas, Stance::Defensive)->legs, 'the condor stays');
        self::assertStringContainsString('long vega', $ideas->reasons[0]);

        self::assertNull($this->calendar($this->ideas(CoachFixture::game(ivRank: 0.5)), required: false), 'rich premium is sold, not bought');
    }

    public function testCalendarsLeanWithThePlan(): void
    {
        $bullish = Contract::fromKey($this->calendar($this->ideas(CoachFixture::game(direction: Direction::Bullish, ivRank: 0.1)))->legs[0]['contract']);
        $bearish = Contract::fromKey($this->calendar($this->ideas(CoachFixture::game(direction: Direction::Bearish, ivRank: 0.1)))->legs[0]['contract']);

        self::assertSame(OptionRight::Call, $bullish->right);
        self::assertGreaterThan(100.0, $bullish->strike);
        self::assertSame(OptionRight::Put, $bearish->right);
        self::assertLessThan(100.0, $bearish->strike);
        self::assertNull($this->calendar($this->ideas(CoachFixture::game(TradingGoal::Acquire, Direction::Bullish, ivRank: 0.1)), required: false), 'the goal is the stock');
    }

    public function testACalendarIsSuggestedWhenTheBackMonthHasTheHigherImpliedVolatility(): void
    {
        // Spot variance below its long-run level: the term structure is in contango.
        $game = CoachFixture::game(ivRank: 0.1, state: MarketFixture::state(vol: 0.25, longRunVol: 0.35));

        [$short, $long] = array_map(static fn (array $leg): Contract => Contract::fromKey($leg['contract']), $this->calendar($this->ideas($game))->legs);

        self::assertGreaterThan(round($game->snapshot()->iv($short) * 100), round($game->snapshot()->iv($long) * 100));
    }

    public function testNoCalendarWhenEarningsFallBetweenItsExpiries(): void
    {
        $front = CoachFixture::expiry(CoachFixture::game(), Coach::ENTRY_DTE);
        $earnings = TradingCalendar::addTradingDays($front, 5);
        $game = CoachFixture::game(ivRank: 0.1, state: MarketFixture::state(earnings: new EarningsEvent($earnings, 0.05)));

        $ideas = $this->ideas($game);

        self::assertNull($this->calendar($ideas, required: false));
        self::assertStringContainsString(\sprintf('No calendar: earnings on %s', $earnings->format('M j')), implode(' ', $ideas->reasons));
    }

    public function testNoIdeasWhenBuyingPowerIsUsed(): void
    {
        $game = CoachFixture::game();

        $report = $this->review($game, margin: 45_000);

        self::assertSame(['Portfolio'], array_map(static fn (Advice $advice): string => $advice->title, $report->items));
    }

    private function review(Game $game, ?float $margin = null): CoachReport
    {
        $market = $game->snapshot();

        return Coach::review($game, $market, CoachFixture::views($game), $game->portfolio->netLiquidation($market), $margin ?? MarginCalculator::requirement($game->portfolio->positions, $market));
    }

    private function ideas(Game $game): Advice
    {
        $items = $this->review($game)->items;
        $ideas = end($items);
        self::assertStringStartsWith('New trade ideas', $ideas->title);

        return $ideas;
    }

    /** @return list<array{Contract, int}> */
    private function legs(Suggestion $suggestion): array
    {
        return array_map(static fn (array $leg): array => [Contract::fromKey($leg['contract']), $leg['quantity']], $suggestion->legs);
    }

    /** Cash at expiry for a stock price: the order's credit or debit plus the intrinsic values. */
    private function payoff(Suggestion $suggestion, float $price): float
    {
        $cash = $suggestion->netPrice;
        foreach ($this->legs($suggestion) as [$contract, $quantity]) {
            $cash += $quantity * $contract->multiplier() * $contract->intrinsic($price);
        }

        return $cash;
    }

    private function suggestion(Advice $advice, string $start): ?Suggestion
    {
        foreach ($advice->suggestions as $suggestion) {
            if (str_starts_with($suggestion->text, $start)) {
                return $suggestion;
            }
        }

        return null;
    }

    private function withText(Advice $advice, string $text): ?Suggestion
    {
        foreach ($advice->suggestions as $suggestion) {
            if (str_contains($suggestion->text, $text)) {
                return $suggestion;
            }
        }

        return null;
    }

    private function ratio(Advice $ideas): ?Suggestion
    {
        foreach ($ideas->suggestions as $suggestion) {
            if (str_contains($suggestion->text, 'put ratio spread')) {
                return $suggestion;
            }
        }

        return null;
    }

    /** Cash to close a long 95 put and two short 90 puts at today's prices. */
    private function closeCash(Game $game): float
    {
        $market = $game->snapshot();

        return ($market->quote(CoachFixture::option($game, OptionRight::Put, 95, 45))->fillPrice(-1) - 2 * $market->quote(CoachFixture::option($game, OptionRight::Put, 90, 45))->fillPrice(2)) * Contract::MULTIPLIER;
    }

    /** Opens a 1×2 put ratio spread, 95/90, at prices that give the P&L. */
    private function openRatio(Game $game, float $pnl): void
    {
        $long = CoachFixture::option($game, OptionRight::Put, 95, 45);
        $bid = $game->snapshot()->quote($long)->fillPrice(-1);
        $credit = $pnl - $this->closeCash($game);
        CoachFixture::open($game, $long, 1, $bid);
        CoachFixture::open($game, CoachFixture::option($game, OptionRight::Put, 90, 45), -2, ($credit / Contract::MULTIPLIER + $bid) / 2);
    }

    /**
     * Sells the 90 put and the 110 call and buys the 85 put and the 115 call of a later expiry.
     *
     * @return float P&L of closing the trade at the bid and ask of today
     */
    private function openDoubleDiagonal(Game $game, float $shortPrice, float $longPrice, int $frontDays = 45, int $backDays = 75): float
    {
        $pnl = 0.0;
        foreach ([[OptionRight::Put, 90, 85], [OptionRight::Call, 110, 115]] as [$right, $short, $long]) {
            $front = CoachFixture::option($game, $right, $short, $frontDays);
            $back = CoachFixture::option($game, $right, $long, $backDays);
            self::assertSame([(float) $short, (float) $long], [$front->strike, $back->strike]);
            CoachFixture::open($game, $front, -1, $shortPrice);
            CoachFixture::open($game, $back, 1, $longPrice);
            $pnl += 100 * ($shortPrice - $game->snapshot()->quote($front)->ask + $game->snapshot()->quote($back)->bid - $longPrice);
        }

        return $pnl;
    }

    /** P&L at the first expiry with the stock at the better short strike: the shorts are worth nothing there. */
    private function doubleDiagonalPeak(Game $game): float
    {
        $market = $game->snapshot();
        $positions = array_values($game->portfolio->positions);
        $first = min(array_map(static fn (Position $position): \DateTimeImmutable => $position->contract->expiry, $positions));
        $peak = -\INF;
        foreach ([90.0, 110.0] as $spot) {
            $pnl = 0.0;
            foreach ($positions as $position) {
                $contract = $position->contract;
                $t = TradingCalendar::yearFraction($first, $contract->expiry);
                $value = $t > 0 ? AmericanPricer::price($contract->right, $spot, $contract->strike, $t, $market->params->riskFreeRate, $market->params->dividendYield, $market->iv($contract)) : 0.0;
                $pnl += 100 * $position->quantity * ($value - $position->averagePrice);
            }
            $peak = max($peak, $pnl);
        }

        return $peak;
    }

    /** The suggestion whose legs sit in two expiries. */
    private function calendar(Advice $advice, bool $required = true): ?Suggestion
    {
        foreach ($advice->suggestions as $suggestion) {
            $expiries = array_unique(array_map(static fn (array $leg): string => Contract::fromKey($leg['contract'])->expiry->format('Y-m-d'), $suggestion->legs));
            if (2 === \count($expiries)) {
                return $suggestion;
            }
        }
        if ($required) {
            self::fail(\sprintf('No calendar in "%s": %s', $advice->title, implode(' / ', array_map(static fn (Suggestion $s): string => $s->text, $advice->suggestions))));
        }

        return null;
    }

    private function stance(Advice $advice, Stance $stance): Suggestion
    {
        foreach ($advice->suggestions as $suggestion) {
            if ($suggestion->stance === $stance) {
                return $suggestion;
            }
        }
        self::fail(\sprintf('No %s suggestion in "%s": %s', $stance->value, $advice->title, implode(' / ', array_map(static fn (Suggestion $s): string => $s->stance->value.': '.$s->text, $advice->suggestions))));
    }

    private function putAtDelta(Game $game, float $delta, int $days): Contract
    {
        $expiry = CoachFixture::expiry($game, $days);

        return Contract::option(OptionRight::Put, StrikeFinder::byDelta($game->snapshot(), OptionRight::Put, $expiry, $delta), $expiry);
    }

    private function callAtDelta(Game $game, float $delta, int $days): Contract
    {
        $expiry = CoachFixture::expiry($game, $days);

        return Contract::option(OptionRight::Call, StrikeFinder::byDelta($game->snapshot(), OptionRight::Call, $expiry, $delta), $expiry);
    }

    /**
     * Sells at the price where buying back at today's ask locks in the given share of the credit.
     */
    private function sellAtProfit(Game $game, Contract $contract, int $contracts, float $profit): void
    {
        CoachFixture::open($game, $contract, -$contracts, $game->snapshot()->quote($contract)->ask / (1 - $profit));
    }

    /**
     * @param list<array{contract: string, quantity: int}> $legs
     */
    private function delta(Game $game, array $legs): float
    {
        $delta = 0.0;
        foreach ($legs as $leg) {
            $delta += $leg['quantity'] * $game->snapshot()->quote(Contract::fromKey($leg['contract']))->greeks->delta;
        }

        return $delta;
    }

    /** @return list<string> */
    private function rights(Suggestion $suggestion): array
    {
        return array_values(array_unique(array_map(static fn (array $leg): string => Contract::fromKey($leg['contract'])->right->value, $suggestion->legs)));
    }

    /** @return list<Position> */
    private function positions(Suggestion $suggestion, float $scale = 1.0): array
    {
        return array_map(static fn (array $leg): Position => new Position(Contract::fromKey($leg['contract']), (int) round($leg['quantity'] * $scale), 0.0, 0), $suggestion->legs);
    }
}

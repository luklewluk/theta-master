<?php

namespace App\Tests\Game;

use App\Game\Game;
use App\Game\GameConfig;
use App\Game\GameEngine;
use App\Game\GameStatus;
use App\Game\MarketSource;
use App\Game\VolatilityLevel;
use App\History\HistoricalMarket;
use App\History\ScenarioPicker;
use App\History\ScenarioRepository;
use App\Market\EarningsEvent;
use App\Market\TradingCalendar;
use App\Tests\Support\HistoryFixture;
use App\Tests\Support\HistoryResponses;
use App\Trading\Contract;
use App\Trading\OrderLeg;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class GameEngineTest extends TestCase
{
    private GameEngine $engine;
    private ScenarioRepository $repository;

    protected function setUp(): void
    {
        $this->repository = HistoryFixture::repository();
        $this->engine = new GameEngine(new MockClock('2027-01-06 18:00:00'), HistoryFixture::picker($this->repository), $this->repository);
    }

    public function testNewGameStartsWithAYearOfHistoryAtTheChosenPrice(): void
    {
        $game = $this->engine->newGame($this->config(startingPrice: 80.0));

        self::assertSame(GameEngine::PRE_HISTORY_DAYS, $game->history->count());
        self::assertSame(80.0, $game->market->spot);
        self::assertEqualsWithDelta(80.0, $game->history->last('close'), 1e-3);
        self::assertSame('2027-01-06', $game->market->date->format('Y-m-d'));
        self::assertNotNull($game->history->historicalVol(20));
        self::assertSame(0, $game->day);
        self::assertSame(100_000.0, $game->portfolio->cash);
    }

    public function testTheSameSeedReplaysTheSameMarket(): void
    {
        $first = $this->engine->newGame($this->config());
        $second = $this->engine->newGame($this->config());
        $this->engine->advance($first, 10);
        $this->engine->advance($second, 10);

        self::assertSame($first->ticker, $second->ticker);
        self::assertSame($first->market->spot, $second->market->spot);
        self::assertSame($first->history->last('iv30'), $second->history->last('iv30'));
    }

    public function testAGameSurvivesTheSession(): void
    {
        $game = $this->engine->newGame($this->config());
        $this->engine->advance($game, 3);

        $restored = unserialize(serialize($game));
        $this->engine->advance($game, 5);
        $this->engine->advance($restored, 5);

        self::assertInstanceOf(Game::class, $restored);
        self::assertSame($game->market->spot, $restored->market->spot);
    }

    public function testThePlanComesFromTheConfigAndSurvivesTheSession(): void
    {
        $config = $this->config();
        $config->goal = \App\Game\TradingGoal::Acquire;
        $config->direction = \App\Game\Direction::Bearish;
        $config->targetDelta = 0.35;

        $restored = unserialize(serialize($this->engine->newGame($config)));

        self::assertSame(\App\Game\TradingGoal::Acquire, $restored->goal);
        self::assertSame(\App\Game\Direction::Bearish, $restored->direction);
        self::assertSame(0.35, $restored->targetDelta());
    }

    public function testAdvanceSkipsWeekendsAndAccruesInterest(): void
    {
        $game = $this->engine->newGame($this->config());

        $report = $this->engine->advance($game, 3);

        self::assertSame(3, $report->days);
        self::assertSame('2027-01-11', $game->market->date->format('Y-m-d'), 'Wednesday plus three trading days is Monday');
        self::assertEqualsWithDelta(100_000 * 0.04 * 5 / 365, $game->portfolio->interest, 0.01);
        self::assertSame(GameEngine::PRE_HISTORY_DAYS + 3, $game->history->count());
    }

    public function testCashEarnsNothingWhenInterestIsOff(): void
    {
        $game = $this->engine->newGame($this->config(cashInterest: false));

        $this->engine->advance($game, 3);

        self::assertSame(0.0, $game->portfolio->interest);
        self::assertSame(100_000.0, $game->portfolio->cash);
    }

    public function testNegativeCashIsChargedWhenInterestIsOff(): void
    {
        $game = $this->engine->newGame($this->config(cashInterest: false));
        self::assertTrue($this->engine->placeOrder($game, [new OrderLeg(Contract::stock(), 1_500)])->accepted());
        $cash = $game->portfolio->cash;
        self::assertLessThan(0, $cash);

        $this->engine->advance($game, 1);

        self::assertEqualsWithDelta($cash * (0.04 + GameEngine::BORROW_SPREAD) / 365, $game->portfolio->interest, 0.01);
    }

    public function testAdvanceToExpirySettlesTheOptions(): void
    {
        $game = $this->engine->newGame($this->config());
        $market = $game->snapshot();
        $expiry = $market->expiries()[1];
        $strike = $market->atmStrike($expiry);
        $call = Contract::option(\App\Pricing\OptionRight::Call, $strike, $expiry);
        $put = Contract::option(\App\Pricing\OptionRight::Put, $strike, $expiry);
        self::assertTrue($this->engine->placeOrder($game, [new OrderLeg($call, 1), new OrderLeg($put, 1)])->accepted());

        $this->engine->advance($game, null);

        self::assertEquals($expiry, $game->market->date);
        self::assertNull($game->portfolio->position($call->key()));
        self::assertNull($game->portfolio->position($put->key()));
        $shares = $game->portfolio->quantity(Contract::STOCK_KEY);
        self::assertContains($shares, [-100, 0, 100], 'the ITM leg is exercised into shares');
    }

    public function testFinishesAfterTheConfiguredLength(): void
    {
        $game = $this->engine->newGame($this->config(gameLength: 5));

        $report = $this->engine->advance($game, 20);

        self::assertSame(5, $report->days);
        self::assertSame(GameStatus::Finished, $game->status);
        self::assertFalse($this->engine->placeOrder($game, [new OrderLeg(Contract::stock(), 1)])->accepted());
    }

    public function testUnmetMarginCallLiquidatesAtTheNextClose(): void
    {
        $game = $this->engine->newGame($this->config());
        $market = $game->snapshot();
        $expiry = $market->expiries()[3];
        $put = Contract::option(\App\Pricing\OptionRight::Put, $market->atmStrike($expiry), $expiry);
        self::assertTrue($this->engine->placeOrder($game, [new OrderLeg($put, -4)])->accepted());
        // Withdraw cash so the requirement is above net liquidation.
        $game->portfolio->cash -= $game->portfolio->netLiquidation($market) - 3_000;

        $this->engine->advance($game, 1);
        self::assertSame(1, $game->marginCallDay);
        self::assertNotNull($game->portfolio->position($put->key()));

        $this->engine->advance($game, 1);
        self::assertNull($game->marginCallDay);
        self::assertNull($game->portfolio->position($put->key()), 'the short puts are liquidated');
        self::assertStringContainsString('Liquidated', implode(' ', array_map(static fn ($entry): string => $entry->message, $game->log)));
    }

    public function testExerciseTurnsALongCallIntoShares(): void
    {
        $game = $this->engine->newGame($this->config());
        $market = $game->snapshot();
        $expiry = $market->expiries()[2];
        $call = Contract::option(\App\Pricing\OptionRight::Call, $market->strikes($expiry)[2], $expiry);
        $this->engine->placeOrder($game, [new OrderLeg($call, 2)]);

        self::assertNull($this->engine->exercise($game, $call->key(), 1));

        self::assertSame(1, $game->portfolio->quantity($call->key()));
        self::assertSame(100, $game->portfolio->quantity(Contract::STOCK_KEY));
        self::assertSame($call->strike, $game->portfolio->position(Contract::STOCK_KEY)->averagePrice);
        self::assertSame(\sprintf('Exercised: received 100 shares at $%s.', number_format($call->strike, 2)), end($game->log)->message);
        self::assertNotNull($this->engine->exercise($game, Contract::STOCK_KEY, 1));
    }

    public function testHistoricalGameStartsWithAYearOfRealPricesOnTheGameCalendar(): void
    {
        $game = $this->engine->newGame($this->historicalConfig());
        $scenario = $game->scenario;
        self::assertNotNull($scenario);
        $data = $this->repository->load($scenario->symbol);

        self::assertSame(GameEngine::PRE_HISTORY_DAYS, $game->history->count());
        self::assertSame($data->close[$scenario->startIndex], $game->market->spot);
        self::assertEqualsWithDelta($data->close[$scenario->startIndex - 100], $game->history->close[GameEngine::PRE_HISTORY_DAYS - 101], 1e-4);
        self::assertSame('2027-01-06', $game->market->date->format('Y-m-d'));
        self::assertSame('2027-01-05', $game->history->date[GameEngine::PRE_HISTORY_DAYS - 2]);
        self::assertNotSame($scenario->symbol, $game->ticker);
        self::assertFalse($game->isRevealed());
        self::assertStringNotContainsString($scenario->symbol, implode(' ', array_map(static fn ($entry): string => $entry->message, $game->log)));
    }

    public function testACheapHistoricalStockStartsAtFiftyOrMore(): void
    {
        $repository = HistoryFixture::repository(new HistoryResponses(0.01));
        $engine = new GameEngine(new MockClock('2027-01-06 18:00:00'), HistoryFixture::picker($repository), $repository);
        $game = $engine->newGame($this->historicalConfig());
        $raw = $repository->load($game->scenario->symbol);
        $start = $game->scenario->startIndex;

        self::assertGreaterThanOrEqual(ScenarioPicker::MIN_PRICE, $game->market->spot);
        $engine->advance($game, 1);
        self::assertEqualsWithDelta($raw->close[$start + 1] * $game->scenario->priceScale, $game->market->spot, 1e-9);

        $engine->end($game);
        self::assertStringContainsString(\sprintf('Prices in the game were %d times the real ones.', $game->scenario->priceScale), end($game->log)->message);
    }

    public function testARandomSimulatedStartIsFiftyOrMore(): void
    {
        foreach (range(1, 20) as $seed) {
            $config = $this->config(startingPrice: null);
            $config->seed = $seed;

            self::assertGreaterThanOrEqual(50.0, $this->engine->newGame($config)->market->spot);
        }
    }

    public function testHistoricalGameReplaysTheRealCloses(): void
    {
        $game = $this->engine->newGame($this->historicalConfig());
        $data = $this->repository->load($game->scenario->symbol);
        $start = $game->scenario->startIndex;

        $this->engine->advance($game, 5);

        self::assertSame($data->close[$start + 5], $game->market->spot);
        self::assertEqualsWithDelta($data->open[$start + 3], $game->history->open[GameEngine::PRE_HISTORY_DAYS + 2], 1e-4);
        self::assertSame('2027-01-13', $game->market->date->format('Y-m-d'));
    }

    public function testASplitOfTheRealStockDoesNotChangeTheGame(): void
    {
        $game = $this->engine->newGame($this->historicalConfig());
        $this->engine->advance($game, 5);
        $control = unserialize(serialize($game));
        // Yahoo divides all past prices by 10 after a 10 for 1 split. The data is downloaded again every week.
        $split = HistoryFixture::repository(new HistoryResponses(0.1));
        $engine = new GameEngine(new MockClock('2027-01-06 18:00:00'), HistoryFixture::picker($split), $split);

        $engine->advance($game, 3);
        $this->engine->advance($control, 3);

        self::assertEqualsWithDelta($control->market->spot, $game->market->spot, 1e-6);
        self::assertEqualsWithDelta($control->history->last('open'), $game->history->last('open'), 1e-6);
        self::assertEqualsWithDelta($control->market->variance, $game->market->variance, 1e-9);
    }

    public function testHistoricalGameFinishesAtTheEndOfTheData(): void
    {
        $game = $this->engine->newGame($this->historicalConfig());
        $remaining = $this->repository->load($game->scenario->symbol)->count() - 1 - $game->scenario->startIndex;

        while ($game->isActive()) {
            $this->engine->advance($game, 30);
        }

        self::assertSame($remaining, $game->day);
        self::assertSame(GameStatus::Finished, $game->status);
        self::assertTrue($game->isRevealed());
        self::assertStringContainsString('It was '.$game->scenario->name, end($game->log)->message);
    }

    public function testEndingAGameRevealsTheStock(): void
    {
        $game = $this->engine->newGame($this->historicalConfig());
        $this->engine->advance($game, 3);
        $data = $this->repository->load($game->scenario->symbol);

        $this->engine->end($game);

        self::assertSame(GameStatus::Finished, $game->status);
        self::assertTrue($game->isRevealed());
        self::assertSame(\sprintf('It was %s (%s), from %s to %s.', $game->scenario->name, $game->scenario->symbol, $game->scenario->startDate, $data->dates[$game->scenario->startIndex + 3]), end($game->log)->message);
    }

    public function testEndingASimulatedGameFinishesIt(): void
    {
        $game = $this->engine->newGame($this->config());

        $this->engine->end($game);

        self::assertSame(GameStatus::Finished, $game->status);
        self::assertFalse($game->isRevealed());
        self::assertStringStartsWith('Game ended after 0 trading days.', end($game->log)->message);
    }

    public function testACrashStartsOnTheNextDayAndFallsLikeIn2020(): void
    {
        $config = $this->config();
        $config->earnings = false;
        $game = $this->engine->newGame($config);
        $iv = $game->history->last('iv30');

        $this->engine->armCrash($game);
        self::assertFalse($game->isCrashing());
        self::assertSame(100.0, $game->market->spot);

        $this->engine->advance($game, 1);
        self::assertTrue($game->isCrashing());
        self::assertEqualsWithDelta(99.589, $game->market->spot, 1e-3);

        $game = unserialize(serialize($game));
        $this->engine->advance($game, 17);
        self::assertEqualsWithDelta(sqrt($iv ** 2 + 0.8269 ** 2 - 0.1438 ** 2), $game->history->last('iv30'), 0.01, '16 March, the highest VIX close');

        $this->engine->advance($game, 5);
        self::assertFalse($game->isCrashing());
        self::assertEqualsWithDelta(65.9, $game->market->spot, 0.05);

        $this->engine->armCrash($game);
        self::assertTrue($game->crashArmed, 'a second crash can follow');
    }

    public function testACancelledCrashLeavesTheMarketUnchanged(): void
    {
        $game = $this->engine->newGame($this->config());
        $other = $this->engine->newGame($this->config());

        $this->engine->armCrash($game);
        $this->engine->cancelCrash($game);
        $this->engine->advance($game, 3);
        $this->engine->advance($other, 3);

        self::assertNull($game->stress);
        self::assertSame($other->market->spot, $game->market->spot);
    }

    public function testARunningCrashCannotBeStartedAgain(): void
    {
        $game = $this->engine->newGame($this->config());
        $this->engine->armCrash($game);
        $this->engine->advance($game, 2);

        $this->engine->armCrash($game);

        self::assertFalse($game->crashArmed);
    }

    public function testEarningsMoveToAfterTheCrash(): void
    {
        $game = $this->engine->newGame($this->config());
        $game->market->nextEarnings = new EarningsEvent(TradingCalendar::addTradingDays($game->market->date, 3), 0.05);
        $this->engine->armCrash($game);

        $this->engine->advance($game, 23);

        self::assertGreaterThan($game->market->date, $game->market->nextEarnings->date);
        self::assertStringNotContainsString('reported earnings', implode(' ', array_map(static fn ($entry): string => $entry->message, $game->log)));
    }

    public function testShortPutsGetAMarginCallInACrash(): void
    {
        $game = $this->engine->newGame($this->config());
        $market = $game->snapshot();
        $expiry = array_find($market->expiries(), static fn (\DateTimeImmutable $date): bool => $date > $game->market->date->modify('+45 days'));
        $put = Contract::option(\App\Pricing\OptionRight::Put, $market->atmStrike($expiry), $expiry);
        self::assertTrue($this->engine->placeOrder($game, [new OrderLeg($put, -35)])->accepted());

        $this->engine->armCrash($game);
        $this->engine->advance($game, 23);

        self::assertStringContainsString('Margin call:', implode(' ', array_map(static fn ($entry): string => $entry->message, $game->log)));
    }

    public function testRealReturnsContinueFromTheCrashPrice(): void
    {
        $game = $this->engine->newGame($this->historicalConfig());
        $data = $this->repository->load($game->scenario->symbol);
        $start = $game->scenario->startIndex;
        $this->engine->armCrash($game);
        $this->engine->advance($game, 23);
        $low = $game->market->spot;
        $iv = $game->history->last('iv30');
        self::assertEqualsWithDelta(0.659 * $data->close[$start], $low, 0.001 * $low);

        $this->engine->advance($game, 1);
        self::assertEqualsWithDelta($low * $data->close[$start + 24] / $data->close[$start + 23], $game->market->spot, 1e-6);
        self::assertEqualsWithDelta($iv, $game->history->last('iv30'), 0.06, 'volatility does not drop in one day');

        $this->engine->advance($game, 19);
        $real = HistoricalMarket::state($data, $start + 43, $game->market->date);
        self::assertEqualsWithDelta($real->variance, $game->market->variance, 1e-9);

        $this->engine->end($game);
        self::assertStringContainsString('A stress test replaced part of this period', end($game->log)->message);
    }

    private function historicalConfig(): GameConfig
    {
        $config = $this->config(startingPrice: null);
        $config->market = MarketSource::Historical;

        return $config;
    }

    private function config(?float $startingPrice = 100.0, ?int $gameLength = null, bool $cashInterest = true): GameConfig
    {
        $config = new GameConfig();
        $config->seed = 42;
        $config->startingPrice = $startingPrice;
        $config->volatility = VolatilityLevel::Medium;
        $config->gameLength = $gameLength;
        $config->cashInterest = $cashInterest;

        return $config;
    }
}

<?php

namespace App\Game;

use App\History\HistoricalMarket;
use App\History\ScenarioPicker;
use App\History\ScenarioRepository;
use App\History\Universe;
use App\Market\DayResult;
use App\Market\MarketParameters;
use App\Market\MarketSimulator;
use App\Market\Rng;
use App\Market\TradingCalendar;
use App\Market\VolSurface;
use App\Trading\Contract;
use App\Trading\ExecutionPreview;
use App\Trading\Fill;
use App\Trading\FillKind;
use App\Trading\MarginCalculator;
use App\Trading\OrderExecutor;
use App\Trading\OrderLeg;
use App\Trading\Portfolio;
use App\Trading\Settlement;
use Psr\Clock\ClockInterface;

final class GameEngine
{
    /** Trading days simulated before the game starts, so charts, HV and IV rank exist on day one. */
    public const int PRE_HISTORY_DAYS = 252;
    /** Added to the risk-free rate on a negative cash balance. */
    public const float BORROW_SPREAD = 0.01;
    public const int MAX_ADVANCE_DAYS = 260;

    private readonly MarketSimulator $simulator;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly ScenarioPicker $scenarios,
        private readonly ScenarioRepository $repository,
    ) {
        $this->simulator = new MarketSimulator();
    }

    public function newGame(GameConfig $config): Game
    {
        $seed = $config->seed ?? random_int(1, \PHP_INT_MAX);
        $rng = new Rng($seed);
        if (MarketSource::Historical === $config->market) {
            return $this->newHistoricalGame($config, $seed, $rng);
        }
        $params = MarketParameters::random($rng, $config->volatility->baseVol($rng), $config->riskFreeRate / 100, $config->dividendYield / 100, $config->earnings);
        [$ticker, $company] = NameGenerator::generate($rng);
        $startingPrice = $config->startingPrice ?? round(exp($rng->uniform(log(50), log(400))), 2);

        $today = TradingCalendar::onOrBefore(TradingCalendar::date($this->clock->now()->format('Y-m-d')));
        $state = $this->simulator->initialState(TradingCalendar::addTradingDays($today, -self::PRE_HISTORY_DAYS), 100.0, $params, $rng);
        $history = new History();
        $previous = $state;
        for ($i = 0; $i < self::PRE_HISTORY_DAYS; ++$i) {
            $result = $this->simulator->step($state, $params, $rng, $ticker);
            $previous = $state;
            $state = $result->state;
            $history->record($result->bar, new VolSurface($state, $params), $result->earningsDay);
        }

        // The pre-history ends at the chosen price: returns are kept, prices are scaled.
        $factor = $startingPrice / $state->spot;
        $state->spot = $startingPrice;
        $previous->spot *= $factor;
        $history->scalePrices($factor);

        $game = new Game(bin2hex(random_bytes(8)), $seed, $config, $params, $ticker, $company, $state, new Portfolio($config->startingCash), $history, $rng);
        $game->previousMarket = $previous;
        $history->setLastAccount($this->accountMetrics($game));
        $game->log('info', sprintf('New game: %s (%s) at $%s. Starting cash $%s.', $company, $ticker, number_format($startingPrice, 2), number_format($config->startingCash, 0)));

        return $game;
    }

    /**
     * A real stock and period. The pre-history and every day of the game are real days, moved onto the game calendar.
     */
    private function newHistoricalGame(GameConfig $config, int $seed, Rng $rng): Game
    {
        [$scenario, $data] = $this->scenarios->pick($rng, self::PRE_HISTORY_DAYS, $config->gameLength);
        [$ticker, $company] = NameGenerator::generate($rng, Universe::SECTORS[$scenario->symbol]);
        $params = HistoricalMarket::parameters($data, $scenario, self::PRE_HISTORY_DAYS, $config->riskFreeRate / 100, $config->dividendYield / 100);

        $today = TradingCalendar::onOrBefore(TradingCalendar::date($this->clock->now()->format('Y-m-d')));
        $history = new History();
        $first = $scenario->startIndex - self::PRE_HISTORY_DAYS + 1;
        for ($i = $first; $i <= $scenario->startIndex; ++$i) {
            $date = TradingCalendar::addTradingDays($today, $i - $scenario->startIndex);
            $history->record(HistoricalMarket::bar($data, $i, $date), new VolSurface(HistoricalMarket::state($data, $i, $date), $params), false);
        }

        $state = HistoricalMarket::state($data, $scenario->startIndex, $today);
        $game = new Game(bin2hex(random_bytes(8)), $seed, $config, $params, $ticker, $company, $state, new Portfolio($config->startingCash), $history, $rng, $scenario);
        $game->previousMarket = HistoricalMarket::state($data, $scenario->startIndex - 1, TradingCalendar::previous($today));
        $history->setLastAccount($this->accountMetrics($game));
        $game->log('info', sprintf('New game: %s (%s) at $%s, a real stock and period. Starting cash $%s. End the game to see which one it was.', $company, $ticker, number_format($state->spot, 2), number_format($config->startingCash, 0)));

        return $game;
    }

    /**
     * Ends the game now. A historical game then shows which stock and period it was.
     */
    public function end(Game $game): void
    {
        if (!$game->isActive()) {
            return;
        }
        $game->status = GameStatus::Finished;
        $game->log('info', sprintf('Game ended after %d trading days. Final net liquidation: $%s.', $game->day, number_format($game->portfolio->netLiquidation($game->snapshot()), 2)));
        $this->logReveal($game);
    }

    private function logReveal(Game $game): void
    {
        if (null === $game->scenario) {
            return;
        }
        $data = $this->repository->load($game->scenario->symbol);
        $scale = $game->scenario->priceScale > 1 ? sprintf(' Prices in the game were %d times the real ones.', $game->scenario->priceScale) : '';
        if (null !== $game->stress) {
            $scale .= ' A stress test replaced part of this period with the crash of 2020.';
        }
        $game->log('info', sprintf('It was %s (%s), from %s to %s.%s', $game->scenario->name, $game->scenario->symbol, $game->scenario->startDate, $data->dates[$game->scenario->startIndex + $game->day], $scale));
    }

    /**
     * Advances by a number of trading days, or to the next expiry when $days is null.
     */
    public function advance(Game $game, ?int $days): DayReport
    {
        $fromDate = $game->market->date->format('Y-m-d');
        $fromSpot = $game->market->spot;
        $fromIv = $game->history->last('iv30');
        $fromNetLiq = $game->portfolio->netLiquidation($game->snapshot());
        $logStart = \count($game->log);

        $target = null === $days ? $this->nextExpiry($game) : null;
        $days = min(max($days ?? self::MAX_ADVANCE_DAYS, 1), self::MAX_ADVANCE_DAYS);
        $count = 0;
        while ($game->isActive() && $count < $days) {
            $this->advanceOneDay($game);
            ++$count;
            if (null !== $target && $game->market->date >= $target) {
                break;
            }
        }

        $entries = \array_slice($game->log, $logStart);

        return $game->lastReport = new DayReport(
            $fromDate,
            $game->market->date->format('Y-m-d'),
            $count,
            $game->market->spot / $fromSpot - 1,
            $game->history->last('iv30') - $fromIv,
            $game->portfolio->netLiquidation($game->snapshot()) - $fromNetLiq,
            $entries,
        );
    }

    /**
     * @param list<OrderLeg> $legs
     */
    public function placeOrder(Game $game, array $legs): ExecutionPreview
    {
        $market = $game->snapshot();
        if (!$game->isActive()) {
            return new ExecutionPreview([], 0.0, 0.0, 0.0, 0.0, 0.0, 'The game is over. Start a new game.');
        }

        $orderId = $game->nextOrderId;
        $result = OrderExecutor::execute($game->portfolio, $market, $game->commissions(), $legs, $game->day, $orderId);
        if ($result->accepted()) {
            ++$game->nextOrderId;
            $parts = [];
            foreach ($result->fills as $fill) {
                $parts[] = sprintf('%s %d %s @ %s', $fill['leg']->quantity > 0 ? 'Bought' : 'Sold', abs($fill['leg']->quantity), $fill['leg']->contract->label($game->ticker), number_format($fill['price'], 2));
            }
            $game->log('trade', sprintf('Order #%d: %s. Net %s $%s, commission $%s.', $orderId, implode(', ', $parts), $result->netCash >= 0 ? 'credit' : 'debit', number_format(abs($result->netCash), 2), number_format($result->commission, 2)));
            $game->history->setLastAccount($this->accountMetrics($game));
        }

        return $result;
    }

    public function exercise(Game $game, string $key, int $contracts): ?string
    {
        $position = $game->portfolio->position($key);
        if (!$game->isActive()) {
            return 'The game is over.';
        }
        if (null === $position || $position->contract->isStock() || $position->quantity <= 0) {
            return 'Only long option positions can be exercised.';
        }

        $market = $game->snapshot();
        $fills = Settlement::exercise($game->portfolio, $position->contract, $contracts, $game->day, $market->state->date);
        $this->logSettlement($game, $fills, 'Exercised');
        $game->history->setLastAccount($this->accountMetrics($game));

        return null;
    }

    /**
     * @return array<string, float>
     */
    public function accountMetrics(Game $game): array
    {
        $market = $game->snapshot();
        $views = PortfolioRisk::positions($game->portfolio, $market, false);
        $totals = PortfolioRisk::totals($views);

        return [
            'netLiq' => $game->portfolio->netLiquidation($market),
            'delta' => $totals->delta,
            'gamma' => $totals->gamma,
            'theta' => $totals->theta,
            'vega' => $totals->vega,
            'margin' => MarginCalculator::requirement($game->portfolio->positions, $market),
        ];
    }

    /**
     * The next expiry of an open option position, or the next listed expiry.
     */
    public function nextExpiry(Game $game): \DateTimeImmutable
    {
        $next = null;
        foreach ($game->portfolio->positions as $position) {
            $expiry = $position->contract->expiry;
            if (null !== $expiry && $expiry > $game->market->date && (null === $next || $expiry < $next)) {
                $next = $expiry;
            }
        }

        return $next ?? TradingCalendar::expiries($game->market->date)[0];
    }

    /**
     * The crash of 2020 starts on the next trading day. Without effect while a crash is running.
     */
    public function armCrash(Game $game): void
    {
        $game->crashArmed = $game->isActive() && !$game->isCrashing();
    }

    public function cancelCrash(Game $game): void
    {
        $game->crashArmed = false;
    }

    private function nextDay(Game $game): DayResult
    {
        $previous = $game->market;
        $scenario = $game->scenario;
        if ($game->crashArmed) {
            $game->crashArmed = false;
            $game->stress = new StressTest($game->day, $previous, $game->portfolio->netLiquidation($game->snapshot()), $game->params->kappa, null !== $scenario && Universe::isFund($scenario->symbol));
        }

        $stressDay = null === $game->stress ? 0 : $game->day + 1 - $game->stress->startDay;
        $date = TradingCalendar::next($previous->date);
        $crash = $game->stress?->isCrashDay($stressDay) ? $game->stress->day($stressDay, $date, $game->ticker) : null;
        if (null === $scenario) {
            return $crash ?? $this->simulator->step($previous, $game->params, $game->rng, $game->ticker);
        }

        $data = $this->repository->load($scenario->symbol);
        $index = $scenario->startIndex + $game->day + 1;
        if (null !== $crash) {
            // The real day is skipped. The next real returns continue from the price of the crash.
            $game->stressPriceFactor = $crash->state->spot / ($data->close[$index] * $scenario->priceScale);

            return $crash;
        }

        $real = HistoricalMarket::day($data->scaled($scenario->priceScale * $game->stressPriceFactor), $index, $date, $game->ticker);

        return null === $game->stress ? $real : new DayResult($game->stress->recover($stressDay, $real->state), $real->bar, $real->news, $real->earningsDay);
    }

    private function advanceOneDay(Game $game): void
    {
        $wasStatus = $game->status;
        $previous = $game->market;
        $result = $this->nextDay($game);
        $game->previousMarket = $previous;
        $game->market = $result->state;
        ++$game->day;
        $market = $game->snapshot();
        $portfolio = $game->portfolio;
        $elapsed = TradingCalendar::calendarDays($previous->date, $game->market->date) / 365;

        foreach ($result->news as $headline) {
            $game->log('news', $headline);
        }

        if ($portfolio->cash < 0 || $game->config->cashInterest) {
            $rate = $game->params->riskFreeRate + ($portfolio->cash < 0 ? self::BORROW_SPREAD : 0.0);
            $interest = $portfolio->cash * $rate * $elapsed;
            $portfolio->cash += $interest;
            $portfolio->interest += $interest;
        }

        $shares = $portfolio->quantity(Contract::STOCK_KEY);
        if (0 !== $shares && $game->params->dividendYield > 0) {
            $dividend = $shares * $previous->spot * $game->params->dividendYield * $elapsed;
            $portfolio->cash += $dividend;
            $portfolio->dividends += $dividend;
        }

        $this->logSettlement($game, Settlement::expire($portfolio, $market, $game->day), 'Expiry');
        $this->logSettlement($game, Settlement::earlyAssignments($portfolio, $market, $game->rng, $game->day), 'Early assignment');
        $this->checkMargin($game);

        $dataEnds = null !== $game->scenario && $game->scenario->startIndex + $game->day + 1 >= $this->repository->load($game->scenario->symbol)->count();
        if ($game->isActive() && ($dataEnds || (null !== $game->config->gameLength && $game->day >= $game->config->gameLength))) {
            $game->status = GameStatus::Finished;
            $game->log('info', sprintf('The game is over after %d trading days%s. Final net liquidation: $%s.', $game->day, $dataEnds ? ', at the end of the historical data' : '', number_format($portfolio->netLiquidation($market), 2)));
        }
        if (!$game->isActive() && GameStatus::Active === $wasStatus) {
            $this->logReveal($game);
        }

        $game->history->record($result->bar, $market->surface, $result->earningsDay, $this->accountMetrics($game));
    }

    private function checkMargin(Game $game): void
    {
        $market = $game->snapshot();
        $portfolio = $game->portfolio;
        $netLiq = $portfolio->netLiquidation($market);
        $requirement = MarginCalculator::requirement($portfolio->positions, $market);

        if ($netLiq <= 0) {
            $this->liquidate($game, 0.0);
            $game->status = GameStatus::Bankrupt;
            $game->log('margin', sprintf('Account blown: net liquidation $%s. All positions were closed. Start a new game.', number_format($portfolio->netLiquidation($market), 2)));

            return;
        }

        if ($requirement <= $netLiq) {
            if (null !== $game->marginCallDay) {
                $game->log('margin', 'Margin call met.');
            }
            $game->marginCallDay = null;

            return;
        }

        if (null === $game->marginCallDay) {
            $game->marginCallDay = $game->day;
            $game->log('margin', sprintf('Margin call: requirement $%s is above net liquidation $%s. Reduce risk or positions will be liquidated at the next close.', number_format($requirement, 2), number_format($netLiq, 2)));

            return;
        }

        $this->liquidate($game, $netLiq);
        $game->marginCallDay = null;
    }

    /**
     * Closes positions, the one that frees the most margin first, until the requirement is met.
     */
    private function liquidate(Game $game, float $netLiq): void
    {
        $market = $game->snapshot();
        $portfolio = $game->portfolio;

        while ([] !== $portfolio->positions) {
            $requirement = MarginCalculator::requirement($portfolio->positions, $market);
            if ($netLiq > 0 && $requirement <= $portfolio->netLiquidation($market)) {
                break;
            }
            $best = null;
            $bestRequirement = \INF;
            foreach ($portfolio->positions as $key => $position) {
                $others = $portfolio->positions;
                unset($others[$key]);
                $without = MarginCalculator::requirement($others, $market);
                if ($without < $bestRequirement) {
                    $best = $position;
                    $bestRequirement = $without;
                }
            }
            OrderExecutor::execute($portfolio, $market, $game->commissions(), [new OrderLeg($best->contract, -$best->quantity)], $game->day, 0, FillKind::Liquidation, false);
            $game->log('margin', sprintf('Liquidated: %s %d %s.', $best->quantity > 0 ? 'sold' : 'bought', abs($best->quantity), $best->contract->label($game->ticker)));
        }
    }

    /**
     * @param list<Fill> $fills
     */
    private function logSettlement(Game $game, array $fills, string $title): void
    {
        foreach ($fills as $fill) {
            $label = $fill->contract->label($game->ticker);
            $message = match ($fill->kind) {
                FillKind::Expiration => sprintf('%s: %s %d %s expired worthless.', $title, $fill->quantity < 0 ? 'long' : 'short', abs($fill->quantity), $label),
                FillKind::Exercise, FillKind::Assignment => $fill->contract->isStock()
                    ? sprintf('%s: %s %d shares at $%s.', $title, $fill->quantity > 0 ? 'received' : 'delivered', abs($fill->quantity), number_format($fill->price, 2))
                    : sprintf('%s: %s %d %s.', $title, FillKind::Exercise === $fill->kind ? 'exercised' : 'assigned on', abs($fill->quantity), $label),
                default => sprintf('%s: %d %s.', $title, $fill->quantity, $label),
            };
            $game->log(FillKind::Assignment === $fill->kind ? 'assignment' : (FillKind::Expiration === $fill->kind ? 'expiration' : 'exercise'), $message);
        }
    }
}

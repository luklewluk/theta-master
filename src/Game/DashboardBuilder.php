<?php

namespace App\Game;

use App\Coach\Coach;
use App\History\ScenarioRepository;
use App\Market\CrashPath;
use App\Market\MarketSnapshot;
use App\Market\TradingCalendar;
use App\Market\VolSurface;
use App\Trading\MarginCalculator;
use App\Trading\Strategy;

/**
 * Everything the dashboard shows about one day of a game.
 */
final class DashboardBuilder
{
    public function __construct(
        private readonly ChainProvider $chains,
        private readonly ScenarioRepository $scenarios,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Game $game, ?string $expiry): array
    {
        $market = $game->snapshot();
        $expiries = $this->expiries($game, $market);
        $selected = $this->selectedExpiry($expiries, $expiry);
        $positions = PortfolioRisk::positions($game->portfolio, $market);
        $netLiq = $game->portfolio->netLiquidation($market);
        $margin = MarginCalculator::requirement($game->portfolio->positions, $market);
        $previousNetLiq = $game->history->last('netLiq', 1) ?? $game->config->startingCash;
        $reveal = $this->reveal($game);

        return [
            'game' => $game,
            'market' => $this->metrics($game, $market),
            'expiries' => $expiries,
            'selectedExpiry' => $selected,
            'chain' => $this->chains->chain($game, TradingCalendar::date($selected['date'])),
            'positions' => $positions,
            'totals' => PortfolioRisk::totals($positions),
            'coach' => Coach::review($game, $market, $positions, $netLiq, $margin),
            'goals' => TradingGoal::cases(),
            'directions' => Direction::cases(),
            'account' => [
                'netLiq' => $netLiq,
                'cash' => $game->portfolio->cash,
                'margin' => $margin,
                'buyingPower' => $netLiq - $margin,
                'dayPnl' => $netLiq - $previousNetLiq,
                'totalPnl' => $netLiq - $game->config->startingCash,
                'realizedPnl' => $game->portfolio->realizedPnl,
                'commissions' => $game->portfolio->commissions,
                'interest' => $game->portfolio->interest,
                'dividends' => $game->portfolio->dividends,
            ],
            'performance' => $this->performance($game),
            'reveal' => $reveal,
            'stress' => [
                'running' => $game->isCrashing(),
                'day' => null === $game->stress ? 0 : $game->day - $game->stress->startDay,
                'length' => CrashPath::length(),
                'spotChange' => null === $game->stress ? 0.0 : $market->spot() / $game->stress->start->spot - 1,
                'netLiqChange' => null === $game->stress ? 0.0 : $netLiq - $game->stress->startNetLiq,
            ],
            'strategies' => $this->strategies(),
            'charts' => $this->charts($game, $market, $expiries, $selected, $reveal['dates'] ?? $game->history->date),
            'ticketExpiries' => array_map(fn (array $e): array => ['date' => $e['date'], 'label' => $e['label'], 'strikes' => $market->strikes(TradingCalendar::date($e['date']))], $expiries),
            'log' => array_reverse(\array_slice($game->log, -60)),
        ];
    }

    /**
     * @return list<array{date: string, label: string, dte: int, monthly: bool, atmVol: float, expectedMove: float, atmStrike: float}>
     */
    private function expiries(Game $game, MarketSnapshot $market): array
    {
        $rows = [];
        foreach ($market->expiries() as $date) {
            $t = $market->yearsTo($date);
            $atmVol = $market->surface->atmVol($t);
            $rows[] = [
                'date' => $date->format('Y-m-d'),
                'label' => $date->format('M j'.($date->format('Y') !== $game->market->date->format('Y') ? " 'y" : '')),
                'dte' => TradingCalendar::calendarDays($game->market->date, $date),
                'monthly' => TradingCalendar::isMonthly($date),
                'atmVol' => $atmVol,
                // An ATM straddle costs about 0.8 standard deviations of the move.
                'expectedMove' => $market->spot() * $atmVol * sqrt($t) * sqrt(2 / M_PI),
                'atmStrike' => $market->atmStrike($date),
            ];
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $expiries
     *
     * @return array<string, mixed>
     */
    private function selectedExpiry(array $expiries, ?string $requested): array
    {
        foreach ($expiries as $expiry) {
            if ($expiry['date'] === $requested) {
                return $expiry;
            }
        }
        foreach ($expiries as $expiry) {
            if ($expiry['dte'] >= 25) {
                return $expiry;
            }
        }

        return $expiries[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function metrics(Game $game, MarketSnapshot $market): array
    {
        $history = $game->history;
        $surface = $market->surface;
        $iv30 = $surface->atmVol(30 / 365);
        $iv90 = $surface->atmVol(90 / 365);
        // The shape is read without earnings: the kink before a report is shown on its own.
        $slope = $surface->atmVol(90 / 365, false) - $surface->atmVol(30 / 365, false);
        $event = $iv30 - $surface->atmVol(30 / 365, false);
        $previousClose = $history->last('close', 1);
        $moments = $history->moments(60);
        $earnings = $game->market->nextEarnings;

        return [
            'spot' => $market->spot(),
            'change' => null === $previousClose ? 0.0 : $market->spot() - $previousClose,
            'changePct' => null === $previousClose ? 0.0 : $market->spot() / $previousClose - 1,
            'bar' => ['open' => $history->last('open'), 'high' => $history->last('high'), 'low' => $history->last('low')],
            'iv30' => $iv30,
            'iv30Change' => $iv30 - ($history->last('iv30', 1) ?? $iv30),
            'iv90' => $iv90,
            'hv20' => $history->historicalVol(20),
            'hv60' => $history->historicalVol(60),
            'ivRank' => $history->ivRank(),
            'ivPercentile' => $history->ivPercentile(),
            'termSlope' => $slope,
            'termShape' => $slope > 0.005 ? 'Contango' : ($slope < -0.005 ? 'Backwardation' : 'Flat'),
            'termEvent' => $event >= 0.005 ? $event : null,
            'rr25' => $surface->riskReversal25(30 / 365),
            'bf25' => $surface->butterfly25(30 / 365),
            'bf10' => $surface->butterfly10(30 / 365),
            'skewness' => $moments[0] ?? null,
            'kurtosis' => $moments[1] ?? null,
            'earnings' => null === $earnings ? null : [
                'date' => $earnings->date,
                'days' => TradingCalendar::calendarDays($game->market->date, $earnings->date),
                'impliedMove' => $earnings->impliedMove,
            ],
            'rate' => $game->params->riskFreeRate,
            'dividendYield' => $game->params->dividendYield,
        ];
    }

    /**
     * @return array<string, float|int|null>
     */
    /**
     * The real stock and period of a historical game that is over.
     *
     * @return array{name: string, symbol: string, from: \DateTimeImmutable, to: \DateTimeImmutable, startPrice: float, endPrice: float, change: float, vixLow: float, vixHigh: float, priceScale: float, stressed: bool, dates: list<string>}|null
     */
    private function reveal(Game $game): ?array
    {
        if (!$game->isRevealed()) {
            return null;
        }
        $scenario = $game->scenario;
        $data = $this->scenarios->load($scenario->symbol);
        $start = $scenario->startIndex;
        $end = $start + $game->day;
        $vix = array_map(static fn (array $vols): float => 100 * $vols[30], \array_slice($data->vols, $start, $game->day + 1));

        return [
            'name' => $scenario->name,
            'symbol' => $scenario->symbol,
            'from' => new \DateTimeImmutable($data->dates[$start]),
            'to' => new \DateTimeImmutable($data->dates[$end]),
            'startPrice' => $data->close[$start],
            'endPrice' => $data->close[$end],
            'change' => $data->close[$end] / $data->close[$start] - 1,
            'vixLow' => min($vix),
            'vixHigh' => max($vix),
            'priceScale' => $scenario->priceScale,
            'stressed' => null !== $game->stress,
            'dates' => \array_slice($data->dates, $end - $game->history->count() + 1, $game->history->count()),
        ];
    }

    private function performance(Game $game): array
    {
        $values = $game->history->netLiquidations();
        $returns = [];
        $peak = $values[0] ?? 0.0;
        $drawdown = 0.0;
        for ($i = 1; $i < \count($values); ++$i) {
            $returns[] = $values[$i - 1] > 0 ? $values[$i] / $values[$i - 1] - 1 : 0.0;
            $peak = max($peak, $values[$i]);
            $drawdown = max($drawdown, $peak > 0 ? 1 - $values[$i] / $peak : 0.0);
        }
        $sharpe = null;
        if (\count($returns) >= 10) {
            $mean = array_sum($returns) / \count($returns);
            $sd = sqrt(array_sum(array_map(static fn (float $r): float => ($r - $mean) ** 2, $returns)) / (\count($returns) - 1));
            $sharpe = $sd > 0 ? ($mean - $game->params->riskFreeRate / 252) / $sd * sqrt(252) : null;
        }

        $closed = array_filter($game->portfolio->fills, static fn ($fill): bool => 0.0 !== $fill->realizedPnl);
        $wins = array_filter($closed, static fn ($fill): bool => $fill->realizedPnl > 0);

        return [
            'return' => $game->config->startingCash > 0 ? (end($values) ?: $game->config->startingCash) / $game->config->startingCash - 1 : 0.0,
            'maxDrawdown' => $drawdown,
            'sharpe' => $sharpe,
            'closingFills' => \count($closed),
            'winRate' => [] === $closed ? null : \count($wins) / \count($closed),
        ];
    }

    /**
     * @return array<string, list<array{value: string, label: string, backExpiry: bool}>>
     */
    private function strategies(): array
    {
        $groups = [];
        foreach (Strategy::cases() as $strategy) {
            $groups[$strategy->group()][] = ['value' => $strategy->value, 'label' => $strategy->label(), 'backExpiry' => $strategy->usesBackExpiry()];
        }

        return $groups;
    }

    /**
     * @param list<array<string, mixed>> $expiries
     * @param array<string, mixed>       $selected
     * @param list<string>               $dates    of the history rows
     *
     * @return array<string, mixed>
     */
    private function charts(Game $game, MarketSnapshot $market, array $expiries, array $selected, array $dates): array
    {
        $history = $game->history;
        $previous = null === $game->previousMarket ? null : new VolSurface($game->previousMarket, $game->params);
        $hv = [];
        for ($i = 0; $i < $history->count(); ++$i) {
            $closes = \array_slice($history->close, max(0, $i - 20), min(21, $i + 1));
            $hv[] = \count($closes) < 21 ? null : round(self::annualizedVol($closes), 5);
        }

        $expiry = TradingCalendar::date($selected['date']);
        $t = $market->yearsTo($expiry);
        $previousT = null === $game->previousMarket ? $t : TradingCalendar::yearFraction($game->previousMarket->date, $expiry);
        $smile = [];
        foreach ($market->strikes($expiry) as $strike) {
            $smile[] = [$strike, round($market->surface->vol($strike, $t), 5), null === $previous ? null : round($previous->vol($strike, $previousT), 5)];
        }

        $monthAgo = $history->count() > 21 ? $history->term[$history->count() - 22] : null;

        return [
            'price' => [
                'dates' => $dates,
                'ohlc' => array_map(null, $history->open, $history->close, $history->low, $history->high),
                'iv30' => $history->iv30,
                'hv20' => $hv,
                'earnings' => $history->earnings,
                'gameStart' => $history->count() - 1 - $game->day,
            ],
            'term' => [
                'today' => array_map(static fn (array $e): array => [$e['dte'], round($e['atmVol'], 5), $e['date']], $expiries),
                'yesterday' => null === $previous ? [] : array_map(static fn (array $e): array => [$e['dte'], round($previous->atmVol(($e['dte'] + TradingCalendar::calendarDays($game->previousMarket->date, $game->market->date)) / 365), 5)], $expiries),
                'monthAgo' => null === $monthAgo ? [] : array_map(null, History::TENORS, $monthAgo),
            ],
            'smile' => [
                'expiry' => $selected['date'],
                'forward' => $market->surface->forward($t),
                'spot' => $market->spot(),
                'points' => $smile,
            ],
            'equity' => [
                'dates' => \array_slice($dates, -($game->day + 1)),
                'netLiq' => \array_slice($history->netLiq, -($game->day + 1)),
                'delta' => \array_slice($history->delta, -($game->day + 1)),
                'theta' => \array_slice($history->theta, -($game->day + 1)),
                'vega' => \array_slice($history->vega, -($game->day + 1)),
                'start' => $game->config->startingCash,
            ],
            'risk' => [
                'maxDays' => $this->lastExpiryDays($game),
            ],
        ];
    }

    private function lastExpiryDays(Game $game): int
    {
        $days = 0;
        foreach ($game->portfolio->positions as $position) {
            if (null !== $position->contract->expiry) {
                $days = max($days, TradingCalendar::calendarDays($game->market->date, $position->contract->expiry));
            }
        }

        return $days;
    }

    /**
     * @param list<float> $closes
     */
    private static function annualizedVol(array $closes): float
    {
        $returns = [];
        for ($i = 1; $i < \count($closes); ++$i) {
            $returns[] = log($closes[$i] / $closes[$i - 1]);
        }
        $mean = array_sum($returns) / \count($returns);

        return sqrt(array_sum(array_map(static fn (float $r): float => ($r - $mean) ** 2, $returns)) / (\count($returns) - 1) * 252);
    }
}

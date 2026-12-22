<?php

namespace App\Game;

use App\History\HistoricalMarket;
use App\Market\CrashPath;
use App\Market\DayBar;
use App\Market\DayResult;
use App\Market\EarningsEvent;
use App\Market\MarketState;
use App\Market\Regime;
use App\Market\TradingCalendar;

/**
 * A replay of the 2020 crash on the stock of the game. Days are counted from 1, the first day of the crash.
 */
final readonly class StressTest
{
    /** Trading days after the crash until a historical game is back at its real volatility. */
    public const int RECOVERY_DAYS = 20;
    private const int EARNINGS_DELAY = 5;
    private const float MIN_VARIANCE = 0.02 ** 2;

    public function __construct(
        /** Day of the game at the last close before the crash. */
        public int $startDay,
        /** The market at that close. */
        public MarketState $start,
        public float $startNetLiq,
        private float $kappa,
        private bool $fund,
    ) {
    }

    public function isCrashDay(int $day): bool
    {
        return $day >= 1 && $day <= CrashPath::length();
    }

    public function day(int $day, \DateTimeImmutable $date, string $ticker): DayResult
    {
        [$open, $high, $low] = CrashPath::DAYS[$day - 1];
        $previousClose = $this->spot($day - 1);
        $state = $this->state($day, $date);

        $news = 1 === $day ? ['Stress test: the crash of 2020 starts.'] : [];
        array_push($news, ...HistoricalMarket::gapNews($ticker, $open - 1));
        if (CrashPath::length() === $day) {
            $news[] = \sprintf('Stress test: the crash is over. %s moved %+.1f%% in %d trading days.', $ticker, ($state->spot / $this->start->spot - 1) * 100, $day);
        }

        return new DayResult($state, new DayBar($date, $previousClose * $open, $previousClose * $high, $previousClose * $low, $state->spot), $news, false);
    }

    /**
     * Moves the volatility of a real day toward the volatility at the end of the crash, less on each day after it.
     */
    public function recover(int $day, MarketState $real): MarketState
    {
        $weight = 1 - ($day - CrashPath::length()) / self::RECOVERY_DAYS;
        if ($weight <= 0) {
            return $real;
        }
        $crash = $this->state(CrashPath::length(), $real->date);
        $blend = static fn (float $from, float $to): float => $weight * $from + (1 - $weight) * $to;

        $state = clone $real;
        $state->variance = $blend($crash->variance, $real->variance);
        $state->marketLongRunVariance = $blend($crash->marketLongRunVariance, $real->marketLongRunVariance);
        $state->skew = $blend($crash->skew, $real->skew);
        $state->smile = min($blend($crash->smile, $real->smile), 1.95 / (1 + abs($state->skew)));

        return $state;
    }

    private function spot(int $day): float
    {
        return $this->start->spot * array_product(array_column(\array_slice(CrashPath::DAYS, 0, $day), 3));
    }

    private function state(int $day, \DateTimeImmutable $date): MarketState
    {
        [, , , , $vols, $volOfVol, $skewIndex] = CrashPath::DAYS[$day - 1];
        [, $longRunBefore] = HistoricalMarket::fitTerm(CrashPath::VOLS_BEFORE, $this->kappa);
        [, $longRun] = HistoricalMarket::fitTerm($vols, $this->kappa);
        // The surface multiplies both variances by the risk premium, and the index vols already contain one.
        $longRun = max($this->start->marketLongRunVariance + ($longRun - $longRunBefore) / $this->start->vrp, self::MIN_VARIANCE);

        // The curves of 2020 are steeper than the model allows, and a plain fit is too high at 30 days.
        // The variance is set from the rise of the VIX instead: the 30-day variance is v g + θ (1 - g).
        $t = 30 / 365;
        $g = (1 - exp(-$this->kappa * $t)) / ($this->kappa * $t);
        $rise = ($vols[30] ** 2 - CrashPath::VOLS_BEFORE[30] ** 2) / $this->start->vrp;
        $variance = $this->start->variance + ($rise - (1 - $g) * ($longRun - $this->start->marketLongRunVariance)) / $g;
        $skew = HistoricalMarket::skew($skewIndex, $this->fund);

        return new MarketState(
            date: $date,
            spot: $this->spot($day),
            variance: max($variance, self::MIN_VARIANCE),
            marketLongRunVariance: $longRun,
            skew: $skew,
            smile: HistoricalMarket::smile($volOfVol, $skew),
            vrp: $this->start->vrp,
            termTilt: $this->start->termTilt,
            squeeze: 0.0,
            regime: Regime::Volatile,
            nextEarnings: $this->earningsAfterTheCrash(),
        );
    }

    private function earningsAfterTheCrash(): ?EarningsEvent
    {
        $earnings = $this->start->nextEarnings;
        if (null === $earnings || $earnings->date > TradingCalendar::addTradingDays($this->start->date, CrashPath::length())) {
            return $earnings;
        }

        return new EarningsEvent(TradingCalendar::addTradingDays($this->start->date, CrashPath::length() + self::EARNINGS_DELAY), $earnings->impliedMove);
    }
}

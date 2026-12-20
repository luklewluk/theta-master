<?php

namespace App\Market;

/**
 * Moves the market by one trading day.
 *
 * - Spot and variance follow a Heston process (full-truncation Euler) with negative
 *   spot/variance correlation, plus Poisson jumps with a negative mean. This gives fat
 *   tails, negative return skewness and the leverage effect.
 * - A hidden regime (calm, normal, volatile, crisis) sets drift, long-run vol and jumps.
 * - Rare short squeezes push the drift up, flip the spot/vol correlation and turn the
 *   skew toward the calls.
 * - The option market's view (long-run variance, risk premium, skew, smile, term tilt)
 *   moves slowly around the realized process, so implied vols lead and lag naturally.
 */
final class MarketSimulator
{
    private const float DT = 1 / 252;
    private const int INTRADAY_STEPS = 26;
    private const float OVERNIGHT_SHARE = 0.25;
    private const float MIN_VARIANCE = 0.05 ** 2;
    private const float MAX_VARIANCE = 2.0 ** 2;
    private const float TERM_PREMIUM = 1.3;

    private const array DOWN_NEWS = ['guidance cut', 'analyst downgrade', 'product recall', 'regulatory probe', 'CFO resigns', 'lost major contract', 'sector selloff'];
    private const array UP_NEWS = ['takeover rumours', 'analyst upgrade', 'major contract win', 'buyback announced', 'positive trial data', 'sector rally'];

    public function step(MarketState $state, MarketParameters $params, Rng $rng, string $ticker = ''): DayResult
    {
        $date = TradingCalendar::next($state->date);
        $regime = $this->nextRegime($state->regime, $rng);
        $squeeze = $this->nextSqueeze($state->squeeze, $regime, $rng);

        $v = max($state->variance, self::MIN_VARIANCE);
        $longRun = ($params->baseVol * $regime->volMultiplier()) ** 2 * (1 + 1.5 * $squeeze);
        $mu = $params->drift + $regime->drift() + 1.2 * $squeeze;
        $correlation = max(-0.95, min(0.95, $params->spotVolCorrelation * (1 - 1.8 * $squeeze)));

        // Shocks: the daily spot shock is the sum of an overnight part and intraday steps.
        $overnightShock = $rng->normal();
        $intradayShocks = [];
        $sum = 0.0;
        for ($i = 0; $i < self::INTRADAY_STEPS; ++$i) {
            $sum += $intradayShocks[] = $rng->normal();
        }
        $spotShock = sqrt(self::OVERNIGHT_SHARE) * $overnightShock + sqrt((1 - self::OVERNIGHT_SHARE) / self::INTRADAY_STEPS) * $sum;
        $varianceShock = $correlation * $spotShock + sqrt(1 - $correlation ** 2) * $rng->normal();

        // Jumps, with the drift compensated so they do not change the expected return.
        $lambda = $params->jumpIntensity * $regime->jumpMultiplier() * self::DT;
        $jump = 0.0;
        for ($n = $rng->poisson($lambda); $n > 0; --$n) {
            $jump += $params->jumpMean + $params->jumpStd * $rng->normal();
        }
        $compensator = $lambda * (exp($params->jumpMean + 0.5 * $params->jumpStd ** 2) - 1);

        $news = [];
        $earnings = $state->nextEarnings;
        $earningsJump = 0.0;
        $earningsDay = false;
        if (null !== $earnings && $earnings->date->format('Y-m-d') === $date->format('Y-m-d')) {
            $earningsDay = true;
            // The realized move is sometimes bigger, usually a bit smaller than priced.
            $earningsJump = sqrt($earnings->variance()) * exp(0.35 * $rng->normal() - 0.1) * $rng->normal();
            $earnings = $this->scheduleEarnings($date, $params, $v, $rng);
        }

        $sd = sqrt($v * self::DT);
        $drift = ($mu - 0.5 * $v) * self::DT - $compensator;
        $overnight = self::OVERNIGHT_SHARE * $drift + sqrt(self::OVERNIGHT_SHARE) * $overnightShock * $sd + $jump + $earningsJump;

        $open = $state->spot * exp($overnight);
        $high = $low = $open;
        $log = log($open);
        $stepDrift = (1 - self::OVERNIGHT_SHARE) * $drift / self::INTRADAY_STEPS;
        $stepSd = sqrt((1 - self::OVERNIGHT_SHARE) / self::INTRADAY_STEPS) * $sd;
        foreach ($intradayShocks as $shock) {
            $log += $stepDrift + $stepSd * $shock;
            $price = exp($log);
            $high = max($high, $price);
            $low = min($low, $price);
        }
        $close = exp($log);

        // Variance: Heston step, then the spikes caused by jumps and earnings surprises.
        $newVariance = $v + $params->kappa * ($longRun - $v) * self::DT + $params->volOfVol * sqrt($v * self::DT) * $varianceShock;
        $newVariance += $jump < 0 ? min((2.5 * $jump) ** 2, 0.08) : (1.2 * $jump) ** 2;
        $newVariance += min(0.5 * $earningsJump ** 2, 0.02);
        $newVariance = min(max($newVariance, self::MIN_VARIANCE), self::MAX_VARIANCE);

        $standardized = (log($close / $state->spot) - $drift) / $sd;

        // The long-run level follows a slow average of the variance, plus a term premium (risk-neutral
        // long-run variance above the real one). The variance is then below it on most days, which gives
        // contango, and above it after spikes, which gives short backwardation episodes. Tuned to about
        // 15% of days in backwardation, as for equity indexes, see MarketRealismTest.
        $marketLongRun = $state->marketLongRunVariance + (self::TERM_PREMIUM * (0.15 * $params->baseVariance() * (1 + $squeeze) + 0.85 * $newVariance) - $state->marketLongRunVariance) / 45;
        $vrp = $state->vrp + 0.03 * ($params->vrpMean - $state->vrp) + 0.012 * $rng->normal() + 0.04 * max(0.0, -$standardized - 1.5);
        $skewTarget = $params->skewMean + $squeeze * (0.35 - $params->skewMean);
        $skew = $state->skew + 0.04 * ($skewTarget - $state->skew) + 0.012 * max(-4.0, min(4.0, $standardized)) + 0.012 * $rng->normal();
        $skew = min(max($skew, -0.9), 0.7);
        $smileTarget = $params->smileMean * ($newVariance / $marketLongRun) ** 0.25;
        $smile = $state->smile + 0.05 * ($smileTarget - $state->smile) + 0.03 * $rng->normal();
        $smile = min(max($smile, 0.3), 1.95 / (1 + abs($skew)));
        $tilt = min(max(0.97 * $state->termTilt + 0.012 * $rng->normal(), -0.15), 0.15);

        $move = $close / $state->spot - 1;
        if ($earningsDay) {
            $news[] = sprintf('%s reported earnings: %+.1f%% (options priced ±%.1f%%).', $ticker, $move * 100, $state->nextEarnings->impliedMove * 100);
        } elseif (abs($jump) > 0.035) {
            $news[] = sprintf('%s gaps %s %.1f%% at the open: %s.', $ticker, $jump > 0 ? 'up' : 'down', abs($open / $state->spot - 1) * 100, $rng->pick($jump > 0 ? self::UP_NEWS : self::DOWN_NEWS));
        }
        if ($squeeze > 0.4 && $state->squeeze <= 0.4) {
            $news[] = sprintf('Heavy call buying in %s: short sellers under pressure.', $ticker);
        }

        return new DayResult(
            new MarketState(
                date: $date,
                spot: $close,
                variance: $newVariance,
                marketLongRunVariance: $marketLongRun,
                skew: $skew,
                smile: $smile,
                vrp: min(max($vrp, 0.95), 1.7),
                termTilt: $tilt,
                squeeze: $squeeze,
                regime: $regime,
                nextEarnings: $earnings,
            ),
            new DayBar($date, $open, $high, $low, $close),
            $news,
            $earningsDay,
        );
    }

    public function initialState(\DateTimeImmutable $date, float $spot, MarketParameters $params, Rng $rng): MarketState
    {
        $regime = $this->weighted(['calm' => 0.35, 'normal' => 0.45, 'volatile' => 0.17, 'crisis' => 0.03], $rng);
        $variance = ($params->baseVol * $regime->volMultiplier()) ** 2 * $rng->uniform(0.7, 1.3);

        return new MarketState(
            date: $date,
            spot: $spot,
            variance: $variance,
            marketLongRunVariance: self::TERM_PREMIUM * $params->baseVariance(),
            skew: $params->skewMean,
            smile: $params->smileMean,
            vrp: $params->vrpMean,
            termTilt: 0.0,
            squeeze: 0.0,
            regime: $regime,
            nextEarnings: $params->earningsEnabled
                ? new EarningsEvent(TradingCalendar::addTradingDays($date, $rng->int(5, 60)), $params->earningsMove * $rng->uniform(0.8, 1.25))
                : null,
        );
    }

    private function scheduleEarnings(\DateTimeImmutable $after, MarketParameters $params, float $variance, Rng $rng): EarningsEvent
    {
        $relativeVol = sqrt($variance) / $params->baseVol;

        return new EarningsEvent(
            TradingCalendar::addTradingDays($after, 63 + $rng->int(-3, 3)),
            $params->earningsMove * $rng->uniform(0.8, 1.25) * sqrt(max(0.5, min(2.0, $relativeVol))),
        );
    }

    private function nextRegime(Regime $regime, Rng $rng): Regime
    {
        if (!$rng->chance(1 / $regime->meanDuration())) {
            return $regime;
        }

        return $this->weighted($regime->transitions(), $rng);
    }

    private function nextSqueeze(float $squeeze, Regime $regime, Rng $rng): float
    {
        $squeeze *= exp(-1 / 12);
        if ($squeeze < 0.05 && Regime::Crisis !== $regime && $rng->chance(0.0012)) {
            return $rng->uniform(0.5, 1.0);
        }

        return $squeeze < 0.02 ? 0.0 : $squeeze;
    }

    /**
     * @param array<string, float> $weights
     */
    private function weighted(array $weights, Rng $rng): Regime
    {
        $draw = $rng->uniform(0, array_sum($weights));
        foreach ($weights as $value => $weight) {
            $draw -= $weight;
            if ($draw <= 0) {
                return Regime::from($value);
            }
        }

        return Regime::from(array_key_last($weights));
    }
}

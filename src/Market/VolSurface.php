<?php

namespace App\Market;

use App\Pricing\BlackScholes;
use App\Pricing\OptionRight;

/**
 * Implied volatility surface of the day.
 *
 * ATM term structure: expected average variance of a mean-reverting process, times the
 * variance risk premium, plus the variance of the next earnings jump for the expiries after it.
 * Contango, backwardation and the IV crush after earnings follow from this formula.
 *
 * Smile: SSVI parametrization, J. Gatheral and A. Jacquier, "Arbitrage-free SVI volatility
 * surfaces", 2014. With gamma = 1/2 and eta (1 + |rho|) <= 2 it has no butterfly arbitrage.
 */
final readonly class VolSurface
{
    private const float MIN_TIME = 1 / (365 * 24);

    public function __construct(
        private MarketState $state,
        private MarketParameters $params,
    ) {
    }

    public function forward(float $t): float
    {
        return $this->state->spot * exp(($this->params->riskFreeRate - $this->params->dividendYield) * $t);
    }

    /** Total implied ATM variance (sigma^2 * T) for an expiry $t years away. */
    /**
     * @param bool $events false leaves out the earnings variance, to read the shape of the curve itself
     */
    public function atmTotalVariance(float $t, bool $events = true): float
    {
        $t = max($t, self::MIN_TIME);
        $kappa = $this->params->kappa;
        $longRun = $this->state->marketLongRunVariance;
        $average = $longRun + ($this->state->variance - $longRun) * (1 - exp(-$kappa * $t)) / ($kappa * $t);
        $jumps = $this->params->jumpIntensity * ($this->params->jumpMean ** 2 + $this->params->jumpStd ** 2);
        $tilt = exp($this->state->termTilt * (1 - exp(-$t / 0.5)));

        $total = $t * $this->state->vrp * ($average + $jumps) * $tilt;

        $event = $this->state->nextEarnings;
        if ($events && null !== $event) {
            $eventTime = TradingCalendar::yearFraction($this->state->date, $event->date);
            if ($eventTime > 0 && $eventTime <= $t + 1e-9) {
                $total += $event->variance();
            }
        }

        return $total;
    }

    public function atmVol(float $t, bool $events = true): float
    {
        return sqrt($this->atmTotalVariance($t, $events) / max($t, self::MIN_TIME));
    }

    public function vol(float $strike, float $t): float
    {
        $t = max($t, self::MIN_TIME);
        $theta = $this->atmTotalVariance($t);
        $rho = $this->state->skew;
        $phi = $this->state->smile / sqrt($theta * (1 + $theta));
        $k = log($strike / $this->forward($t));
        $total = $theta / 2 * (1 + $rho * $phi * $k + sqrt(($phi * $k + $rho) ** 2 + 1 - $rho * $rho));

        return sqrt($total / $t);
    }

    /**
     * Implied vol at the strike with the given Black-Scholes delta (0.25 for a call, -0.25 for a put).
     */
    public function volAtDelta(float $delta, float $t): float
    {
        $right = $delta > 0 ? OptionRight::Call : OptionRight::Put;
        $r = $this->params->riskFreeRate;
        $b = $r - $this->params->dividendYield;
        $vol = $this->atmVol($t);
        for ($i = 0; $i < 6; ++$i) {
            $strike = BlackScholes::strikeForDelta($right, $delta, $this->state->spot, $t, $r, $b, $vol);
            $vol = $this->vol($strike, $t);
        }

        return $vol;
    }

    public function riskReversal25(float $t): float
    {
        return $this->volAtDelta(0.25, $t) - $this->volAtDelta(-0.25, $t);
    }

    public function butterfly25(float $t): float
    {
        return ($this->volAtDelta(0.25, $t) + $this->volAtDelta(-0.25, $t)) / 2 - $this->atmVol($t);
    }

    public function butterfly10(float $t): float
    {
        return ($this->volAtDelta(0.10, $t) + $this->volAtDelta(-0.10, $t)) / 2 - $this->atmVol($t);
    }
}

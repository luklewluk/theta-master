<?php

namespace App\Market;

use App\Pricing\AmericanPricer;
use App\Pricing\Greeks;
use App\Trading\Contract;

/**
 * The market at today's close: model prices, quotes and the listed chain.
 */
final readonly class MarketSnapshot
{
    public VolSurface $surface;

    public function __construct(
        public MarketState $state,
        public MarketParameters $params,
        /** 0 trades at the model price, 1 is a normal market. */
        public float $spreadFactor,
    ) {
        $this->surface = new VolSurface($state, $params);
    }

    public function spot(): float
    {
        return $this->state->spot;
    }

    public function yearsTo(\DateTimeImmutable $expiry): float
    {
        return max(0.0, TradingCalendar::yearFraction($this->state->date, $expiry));
    }

    public function iv(Contract $contract): float
    {
        return $contract->isStock() ? 0.0 : $this->surface->vol($contract->strike, $this->yearsTo($contract->expiry));
    }

    public function quote(Contract $contract, bool $full = false): Quote
    {
        $spot = $this->state->spot;
        if ($contract->isStock()) {
            $spread = $this->spreadFactor > 0 ? max(0.01, round($spot * 0.0001 * $this->spreadFactor, 2)) : 0.0;
            [$bid, $ask] = $this->bidAsk($spot, $spread);

            return new Quote($contract, $bid, $ask, $spot, 0.0, Greeks::forStock($spot), $spot, 0.0);
        }

        $t = $this->yearsTo($contract->expiry);
        $iv = $this->surface->vol($contract->strike, $t);
        $greeks = AmericanPricer::greeks($contract->right, $spot, $contract->strike, $t, $this->params->riskFreeRate, $this->params->dividendYield, $iv, $full);
        [$bid, $ask] = $this->bidAsk($greeks->price, $this->optionSpread($greeks->price, $greeks->delta, $t));

        return new Quote($contract, $bid, $ask, $greeks->price, $iv, $greeks, $contract->intrinsic($spot), $t);
    }

    /**
     * Model value per share in a scenario: spot moved by a factor, implied vols scaled
     * (sticky strike) and time moved forward by calendar days.
     */
    public function value(Contract $contract, float $spotFactor = 1.0, float $volFactor = 1.0, int $daysForward = 0, ?float $iv = null): float
    {
        $spot = $this->state->spot * $spotFactor;
        if ($contract->isStock()) {
            return $spot;
        }

        $t = $this->yearsTo($contract->expiry) - $daysForward / 365;
        if ($t <= 0) {
            return $contract->intrinsic($spot);
        }

        return AmericanPricer::price($contract->right, $spot, $contract->strike, $t, $this->params->riskFreeRate, $this->params->dividendYield, ($iv ?? $this->iv($contract)) * $volFactor);
    }

    /**
     * @return list<\DateTimeImmutable>
     */
    public function expiries(): array
    {
        return TradingCalendar::expiries($this->state->date);
    }

    /**
     * Listed strikes of an expiry, plus the extra strikes (of open positions).
     *
     * @param list<float> $extra
     *
     * @return list<float>
     */
    public function strikes(\DateTimeImmutable $expiry, array $extra = []): array
    {
        $t = max($this->yearsTo($expiry), 1 / 365);
        $step = self::strikeStep($this->state->spot, $t);
        $forward = $this->surface->forward($t);
        $width = $this->surface->atmVol($t) * sqrt($t);
        $atm = (int) round($forward / $step);
        $low = max(1, min((int) floor($forward * exp(-4.0 * $width) / $step), $atm - 6), $atm - 40);
        $high = min(max((int) ceil($forward * exp(3.2 * $width) / $step), $atm + 6), $atm + 40);

        $strikes = [];
        for ($i = $low; $i <= $high; ++$i) {
            $strikes[Contract::formatStrike($i * $step)] = round($i * $step, 2);
        }
        foreach ($extra as $strike) {
            $strikes[Contract::formatStrike($strike)] = $strike;
        }
        sort($strikes);

        return array_values($strikes);
    }

    public function atmStrike(\DateTimeImmutable $expiry): float
    {
        $best = null;
        foreach ($this->strikes($expiry) as $strike) {
            if (null === $best || abs($strike - $this->state->spot) < abs($best - $this->state->spot)) {
                $best = $strike;
            }
        }

        return $best;
    }

    public static function strikeStep(float $spot, float $t): float
    {
        $step = match (true) {
            $spot < 20 => 0.5,
            $spot < 60 => 1.0,
            $spot < 150 => 2.5,
            $spot < 400 => 5.0,
            $spot < 1000 => 10.0,
            default => 25.0,
        };

        return $t > 0.5 ? 2 * $step : $step;
    }

    /** Full bid/ask width of an option. */
    private function optionSpread(float $mid, float $delta, float $t): float
    {
        $spread = 0.02 + 0.012 * $mid ** 0.8;
        if (abs($delta) < 0.1) {
            $spread *= 1.5;
        }
        if ($t > 0.5) {
            $spread *= 1.3;
        }

        return $spread * $this->spreadFactor;
    }

    /**
     * @return array{float, float}
     */
    private function bidAsk(float $mid, float $spread): array
    {
        if ($spread <= 0) {
            return [round($mid, 4), round($mid, 4)];
        }

        $bid = max(0.0, floor(($mid - $spread / 2) * 100 + 1e-9) / 100);
        $ask = max(0.01, ceil(($mid + $spread / 2) * 100 - 1e-9) / 100);

        return [$bid, $ask];
    }
}

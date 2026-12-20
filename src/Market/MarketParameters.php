<?php

namespace App\Market;

/**
 * Hidden character of the underlying, drawn once per game.
 */
final readonly class MarketParameters
{
    public function __construct(
        /** Long-run annualized volatility in the Normal regime. */
        public float $baseVol,
        /** Speed of mean reversion of the variance, per year. */
        public float $kappa,
        /** Heston volatility of variance. */
        public float $volOfVol,
        /** Correlation between spot and variance shocks (leverage effect). */
        public float $spotVolCorrelation,
        public float $drift,
        /** Mean of the SSVI skew parameter rho. */
        public float $skewMean,
        /** Mean of the SSVI smile parameter eta. */
        public float $smileMean,
        /** Mean ratio of implied variance to expected variance. */
        public float $vrpMean,
        /** Jumps per year in the Normal regime. */
        public float $jumpIntensity,
        public float $jumpMean,
        public float $jumpStd,
        /** Typical expected absolute earnings move, as a fraction of spot. */
        public float $earningsMove,
        public float $riskFreeRate,
        public float $dividendYield,
        public bool $earningsEnabled,
    ) {
    }

    public static function random(Rng $rng, float $baseVol, float $riskFreeRate, float $dividendYield, bool $earningsEnabled): self
    {
        $scale = $baseVol / 0.3;

        return new self(
            baseVol: $baseVol,
            kappa: $rng->uniform(2.5, 5.0),
            volOfVol: $rng->uniform(0.35, 0.65) * sqrt($scale),
            spotVolCorrelation: $rng->uniform(-0.8, -0.55),
            drift: $rng->uniform(0.0, 0.1),
            skewMean: $rng->uniform(-0.45, -0.2),
            smileMean: $rng->uniform(0.6, 1.0),
            vrpMean: $rng->uniform(1.08, 1.25),
            jumpIntensity: $rng->uniform(1.0, 3.5),
            jumpMean: -0.025 * $scale,
            jumpStd: 0.035 * $scale,
            earningsMove: $baseVol * $rng->uniform(0.12, 0.24),
            riskFreeRate: $riskFreeRate,
            dividendYield: $dividendYield,
            earningsEnabled: $earningsEnabled,
        );
    }

    public function baseVariance(): float
    {
        return $this->baseVol ** 2;
    }
}

<?php

namespace App\Market;

/**
 * Market at the close of one trading day.
 */
final class MarketState
{
    public function __construct(
        public \DateTimeImmutable $date,
        public float $spot,
        /** Latent instantaneous variance. */
        public float $variance,
        /** Long-run variance believed by the option market. */
        public float $marketLongRunVariance,
        /** SSVI rho: negative for put skew, positive for call skew. */
        public float $skew,
        /** SSVI eta: curvature of the smile. */
        public float $smile,
        /** Ratio of implied to expected variance. */
        public float $vrp,
        /** Small random tilt of the term structure. */
        public float $termTilt,
        /** Intensity of a short squeeze, 0 to 1. */
        public float $squeeze,
        public Regime $regime,
        public ?EarningsEvent $nextEarnings,
    ) {
    }
}

<?php

namespace App\History;

/**
 * Daily history of one stock, aligned with the benchmark and the volatility indexes.
 * Index values are carried forward over the days Cboe does not publish.
 */
final readonly class ScenarioData
{
    /**
     * @param list<string>             $dates     Y-m-d, real trading days
     * @param list<float>              $open
     * @param list<float>              $high
     * @param list<float>              $low
     * @param list<float>              $close
     * @param list<float|null>         $benchmark close of {@see Universe::BENCHMARK}
     * @param list<array<int, float>>  $vols      implied vols as fractions, by maturity in calendar days
     * @param list<float|null>         $volOfVol  VVIX
     * @param list<float|null>         $skew      Cboe SKEW
     */
    public function __construct(
        public string $symbol,
        public array $dates,
        public array $open,
        public array $high,
        public array $low,
        public array $close,
        public array $benchmark,
        public array $vols,
        public array $volOfVol,
        public array $skew,
    ) {
    }

    public function count(): int
    {
        return \count($this->dates);
    }

    /**
     * A day has a usable vol surface: the 30-day VIX, one more maturity, and a benchmark price.
     */
    public function isComplete(int $i): bool
    {
        return isset($this->vols[$i][30]) && \count($this->vols[$i]) >= 2 && null !== $this->benchmark[$i];
    }
}

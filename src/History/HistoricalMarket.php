<?php

namespace App\History;

use App\Market\DayBar;
use App\Market\DayResult;
use App\Market\MarketParameters;
use App\Market\MarketState;
use App\Market\Regime;

/**
 * Builds each day of a historical game from real data: the real bar, and a vol surface fitted
 * to the Cboe indexes (VIX family for the term structure, SKEW for the skew, VVIX for the smile),
 * scaled from the index to the stock by their relative realized volatility.
 */
final class HistoricalMarket
{
    /** Mean reversion used to fit the term structure, as in {@see \App\Market\VolSurface::atmTotalVariance()}. */
    public const float KAPPA = 3.0;
    /** Trading days of returns behind the stock/index volatility ratio of the short end. */
    public const int SCALE_WINDOW = 60;
    /** Trading days behind the ratio of the long end: a stock's recent vol spike is not priced into its long-dated options. */
    public const int LONG_SCALE_WINDOW = 252;
    /** Largest moves left out of each window: an earnings gap is not priced into options outside earnings season. */
    private const int SCALE_TRIM = 2;
    private const float MIN_VARIANCE = 0.02 ** 2;
    private const float GAP_NEWS = 0.05;

    public static function parameters(ScenarioData $data, Scenario $scenario, int $historyDays, float $riskFreeRate, float $dividendYield): MarketParameters
    {
        $vols = [];
        for ($i = $scenario->startIndex - $historyDays + 1; $i <= $scenario->startIndex; ++$i) {
            $vols[] = sqrt(self::state($data, $i, new \DateTimeImmutable())->variance);
        }

        return new MarketParameters(
            baseVol: array_sum($vols) / \count($vols),
            kappa: self::KAPPA,
            volOfVol: 0.5,
            spotVolCorrelation: -0.7,
            drift: 0.0,
            skewMean: -0.35,
            smileMean: 0.8,
            vrpMean: 1.0,
            jumpIntensity: 0.0,
            jumpMean: 0.0,
            jumpStd: 0.0,
            earningsMove: 0.0,
            riskFreeRate: $riskFreeRate,
            dividendYield: $dividendYield,
            earningsEnabled: false,
        );
    }

    public static function day(ScenarioData $data, int $i, \DateTimeImmutable $date, string $ticker): DayResult
    {
        $gap = $i > 0 ? $data->open[$i] / $data->close[$i - 1] - 1 : 0.0;

        return new DayResult(self::state($data, $i, $date), self::bar($data, $i, $date), self::gapNews($ticker, $gap), false);
    }

    /** @return list<string> */
    public static function gapNews(string $ticker, float $gap): array
    {
        return abs($gap) > self::GAP_NEWS ? [\sprintf('%s gaps %s %.1f%% at the open.', $ticker, $gap > 0 ? 'up' : 'down', abs($gap) * 100)] : [];
    }

    public static function bar(ScenarioData $data, int $i, \DateTimeImmutable $date): DayBar
    {
        return new DayBar($date, $data->open[$i], $data->high[$i], $data->low[$i], $data->close[$i]);
    }

    public static function state(ScenarioData $data, int $i, \DateTimeImmutable $date): MarketState
    {
        [$variance, $longRun] = self::fitTerm($data->vols[$i]);
        $skew = self::skew($data->skew[$i], Universe::isFund($data->symbol));

        return new MarketState(
            date: $date,
            spot: $data->close[$i],
            variance: $variance * self::scale($data, $i) ** 2,
            marketLongRunVariance: $longRun * self::scale($data, $i, self::LONG_SCALE_WINDOW) ** 2,
            skew: $skew,
            smile: self::smile($data->volOfVol[$i], $skew),
            vrp: 1.0,
            termTilt: 0.0,
            squeeze: 0.0,
            regime: Regime::Normal,
            nextEarnings: null,
        );
    }

    /**
     * Least-squares fit of IV²(T) = θ + (v − θ)·g(T), with g(T) = (1 − e^{−κT}) / (κT).
     *
     * @param array<int, float> $vols implied vols by maturity in calendar days
     *
     * @return array{float, float} the instantaneous variance v and the long-run variance θ
     */
    public static function fitTerm(array $vols, float $kappa = self::KAPPA): array
    {
        $aa = $ab = $bb = $ay = $by = 0.0;
        foreach ($vols as $days => $vol) {
            $t = $days / 365;
            $a = (1 - exp(-$kappa * $t)) / ($kappa * $t);
            $b = 1 - $a;
            $y = $vol ** 2;
            $aa += $a * $a;
            $ab += $a * $b;
            $bb += $b * $b;
            $ay += $a * $y;
            $by += $b * $y;
        }

        $determinant = $aa * $bb - $ab * $ab;
        if (abs($determinant) < 1e-12) {
            $mean = [] === $vols ? self::MIN_VARIANCE : array_sum(array_map(static fn (float $vol): float => $vol ** 2, $vols)) / \count($vols);

            return [max($mean, self::MIN_VARIANCE), max($mean, self::MIN_VARIANCE)];
        }

        return [
            max(($ay * $bb - $by * $ab) / $determinant, self::MIN_VARIANCE),
            max(($by * $aa - $ay * $ab) / $determinant, self::MIN_VARIANCE),
        ];
    }

    /**
     * Realized volatility of the stock over the benchmark's, from the days up to $i only.
     */
    public static function scale(ScenarioData $data, int $i, int $window = self::SCALE_WINDOW): float
    {
        $stock = $benchmark = [];
        for ($j = max($i - $window + 1, 1); $j <= $i; ++$j) {
            if (null === $data->benchmark[$j] || null === $data->benchmark[$j - 1]) {
                continue;
            }
            $stock[] = log($data->close[$j] / $data->close[$j - 1]);
            $benchmark[] = log($data->benchmark[$j] / $data->benchmark[$j - 1]);
        }
        $benchmarkVol = self::stdev(self::trim($benchmark));
        if (\count($stock) < 20 || $benchmarkVol <= 0) {
            return 1.0;
        }

        return min(max(self::stdev(self::trim($stock)) / $benchmarkVol, 0.6), 5.0);
    }

    /**
     * SSVI rho from the Cboe SKEW index (100 = no tail risk priced, 150 = a lot). Single stocks have a flatter skew than the index.
     */
    public static function skew(?float $skewIndex, bool $fund): float
    {
        $rho = (-0.30 - 0.0117 * (($skewIndex ?? 125.0) - 115)) * ($fund ? 1.0 : 0.7);

        return min(max($rho, -0.9), -0.1);
    }

    /**
     * SSVI eta from VVIX (about 90 on average), within the no-butterfly-arbitrage limit.
     */
    public static function smile(?float $volOfVol, float $rho): float
    {
        $eta = min(max(0.8 * ($volOfVol ?? 90.0) / 90, 0.4), 1.6);

        return min($eta, 1.95 / (1 + abs($rho)));
    }

    /**
     * @param list<float> $returns
     *
     * @return list<float>
     */
    private static function trim(array $returns): array
    {
        usort($returns, static fn (float $a, float $b): int => abs($a) <=> abs($b));

        return \array_slice($returns, 0, -self::SCALE_TRIM);
    }

    /** @param list<float> $values */
    private static function stdev(array $values): float
    {
        $count = \count($values);
        if ($count < 2) {
            return 0.0;
        }
        $mean = array_sum($values) / $count;

        return sqrt(array_sum(array_map(static fn (float $v): float => ($v - $mean) ** 2, $values)) / ($count - 1)) * sqrt(252);
    }
}

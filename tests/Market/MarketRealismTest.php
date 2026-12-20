<?php

namespace App\Tests\Market;

use App\Market\MarketParameters;
use App\Market\MarketSimulator;
use App\Market\Rng;
use App\Market\TradingCalendar;
use App\Market\VolSurface;
use PHPUnit\Framework\TestCase;

/**
 * Statistical properties of simulated markets, on fixed seeds.
 */
final class MarketRealismTest extends TestCase
{
    private const int DAYS = 504;

    public function testSimulatedMarketsBehaveLikeEquities(): void
    {
        $simulator = new MarketSimulator();
        $vols = $kurtosis = $correlations = $premiums = $contango = $backwardation = $riskReversals = $episodes = [];

        foreach (range(1, 8) as $seed) {
            $rng = new Rng($seed);
            $params = MarketParameters::random($rng, 0.3, 0.04, 0.01, true);
            $state = $simulator->initialState(TradingCalendar::date('2027-01-04'), 100, $params, $rng);
            $returns = $ivChanges = $gaps = [];
            $contangoDays = $backwardationDays = $episode = 0;
            $iv = (new VolSurface($state, $params))->atmVol(30 / 365);
            $rr = 0.0;

            for ($day = 0; $day < self::DAYS; ++$day) {
                $next = $simulator->step($state, $params, $rng)->state;
                $returns[] = log($next->spot / $state->spot);
                $surface = new VolSurface($next, $params);
                $newIv = $surface->atmVol(30 / 365);
                $ivChanges[] = $newIv - $iv;
                $iv = $newIv;
                if (\count($returns) >= 20) {
                    $gaps[] = $iv - self::stdev(\array_slice($returns, -20)) * sqrt(252);
                }
                // The shape without earnings: the kink before a report is not backwardation.
                $slope = $surface->atmVol(90 / 365, false) - $surface->atmVol(30 / 365, false);
                $contangoDays += $slope > 0.005 ? 1 : 0;
                if ($slope < -0.005) {
                    ++$backwardationDays;
                    ++$episode;
                } elseif ($episode > 0) {
                    $episodes[] = $episode;
                    $episode = 0;
                }
                $rr += $surface->riskReversal25(30 / 365);
                $state = $next;
            }

            if ($episode > 0) {
                $episodes[] = $episode;
            }
            $vols[] = self::stdev($returns) * sqrt(252);
            $kurtosis[] = self::kurtosis($returns);
            $correlations[] = self::correlation($returns, $ivChanges);
            $premiums[] = array_sum($gaps) / \count($gaps);
            $contango[] = $contangoDays / self::DAYS;
            $backwardation[] = $backwardationDays / self::DAYS;
            $riskReversals[] = $rr / self::DAYS;
        }

        $mean = static fn (array $values): float => array_sum($values) / \count($values);

        self::assertGreaterThan(0.22, $mean($vols), 'realized vol close to the base vol');
        self::assertLessThan(0.45, $mean($vols), 'realized vol close to the base vol');
        self::assertGreaterThan(1.0, $mean($kurtosis), 'fat tails');
        self::assertLessThan(-0.2, $mean($correlations), 'implied vol rises when the stock falls');
        self::assertGreaterThan(0.01, $mean($premiums), 'implied vol above realized vol on average');
        self::assertGreaterThan(0.55, $mean($contango), 'contango most of the time');
        self::assertGreaterThan(0.05, $mean($backwardation), 'backwardation episodes');
        self::assertLessThan(0.20, $mean($backwardation), 'backwardation is the exception');
        sort($episodes);
        self::assertLessThanOrEqual(10, $episodes[intdiv(\count($episodes), 2)], 'a typical backwardation lasts days to weeks');
        self::assertLessThanOrEqual(80, max($episodes), 'no backwardation lasts for months');
        self::assertLessThan(-0.02, $mean($riskReversals), 'put skew');
        self::assertGreaterThan(-0.12, $mean($riskReversals), 'put skew of a single stock, not of an index in a crash');
    }

    public function testSameSeedReplaysTheSameMarket(): void
    {
        $paths = [];
        foreach ([1, 2] as $run) {
            $rng = new Rng(42);
            $params = MarketParameters::random($rng, 0.3, 0.04, 0.01, true);
            $simulator = new MarketSimulator();
            $state = $simulator->initialState(TradingCalendar::date('2027-01-04'), 100, $params, $rng);
            for ($day = 0; $day < 50; ++$day) {
                $state = $simulator->step($state, $params, $rng)->state;
            }
            $paths[$run] = $state->spot;
        }

        self::assertSame($paths[1], $paths[2]);
    }

    /** @param list<float> $values */
    private static function stdev(array $values): float
    {
        $mean = array_sum($values) / \count($values);

        return sqrt(array_sum(array_map(static fn ($v) => ($v - $mean) ** 2, $values)) / \count($values));
    }

    /** @param list<float> $values */
    private static function kurtosis(array $values): float
    {
        $mean = array_sum($values) / \count($values);
        $variance = self::stdev($values) ** 2;

        return array_sum(array_map(static fn ($v) => ($v - $mean) ** 4, $values)) / \count($values) / ($variance ** 2) - 3;
    }

    /**
     * @param list<float> $a
     * @param list<float> $b
     */
    private static function correlation(array $a, array $b): float
    {
        $meanA = array_sum($a) / \count($a);
        $meanB = array_sum($b) / \count($b);
        $covariance = 0.0;
        foreach ($a as $i => $value) {
            $covariance += ($value - $meanA) * ($b[$i] - $meanB);
        }

        return $covariance / \count($a) / (self::stdev($a) * self::stdev($b));
    }
}

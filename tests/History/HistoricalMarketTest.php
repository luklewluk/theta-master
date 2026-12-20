<?php

namespace App\Tests\History;

use App\History\HistoricalMarket;
use App\Market\VolSurface;
use App\Tests\Support\HistoryFixture;
use App\Tests\Support\HistoryResponses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HistoricalMarketTest extends TestCase
{
    /**
     * @param list<int> $maturities
     */
    #[DataProvider('maturities')]
    public function testFitRecoversTheTermStructure(array $maturities): void
    {
        $v = 0.35 ** 2;
        $theta = 0.25 ** 2;
        $vols = [];
        foreach ($maturities as $days) {
            $t = $days / 365;
            $vols[$days] = sqrt($theta + ($v - $theta) * (1 - exp(-3 * $t)) / (3 * $t));
        }

        [$fittedV, $fittedTheta] = HistoricalMarket::fitTerm($vols);

        self::assertEqualsWithDelta($v, $fittedV, 1e-9);
        self::assertEqualsWithDelta($theta, $fittedTheta, 1e-9);
    }

    /** @return iterable<string, array{list<int>}> */
    public static function maturities(): iterable
    {
        yield 'VIX and VIX1Y' => [[30, 365]];
        yield 'all five indexes' => [[9, 30, 93, 182, 365]];
    }

    public function testTermStructureFollowsTheIndexes(): void
    {
        $data = HistoryFixture::repository()->load('SPY');
        $params = HistoricalMarket::parameters($data, new \App\History\Scenario('SPY', 'SPDR', 400, $data->dates[400]), 252, 0.04, 0.01);

        $calm = new VolSurface(HistoricalMarket::state($data, 300, new \DateTimeImmutable('2027-01-04')), $params);
        $spike = new VolSurface(HistoricalMarket::state($data, HistoryResponses::SPIKE_START + 1, new \DateTimeImmutable('2027-01-04')), $params);

        self::assertGreaterThan($calm->atmVol(30 / 365), $calm->atmVol(182 / 365), 'contango while the VIX is below the long run');
        self::assertLessThan($spike->atmVol(30 / 365), $spike->atmVol(182 / 365), 'backwardation in the spike');
        self::assertEqualsWithDelta($data->vols[300][30], $calm->atmVol(30 / 365), 1e-6, 'the benchmark gets the VIX itself');
    }

    public function testStockVolIsTheIndexVolScaledByRealizedVol(): void
    {
        $data = HistoryFixture::repository()->load('AAPL');

        $scale = HistoricalMarket::scale($data, 300);
        $state = HistoricalMarket::state($data, 300, new \DateTimeImmutable('2027-01-04'));

        self::assertGreaterThan(1.2, $scale, 'the synthetic stock moves more than the benchmark');
        self::assertEqualsWithDelta(HistoryResponses::variance(300) * $scale ** 2, $state->variance, 1e-9);
        self::assertEqualsWithDelta(HistoryResponses::LONG_RUN_VOL ** 2 * HistoricalMarket::scale($data, 300, HistoricalMarket::LONG_SCALE_WINDOW) ** 2, $state->marketLongRunVariance, 1e-6, 'the long end follows the long-run ratio');
        self::assertSame($data->close[300], $state->spot);
    }

    public function testScaleUsesOnlyPastDays(): void
    {
        $data = HistoryFixture::repository()->load('AAPL');
        $changed = new \App\History\ScenarioData($data->symbol, $data->dates, $data->open, $data->high, $data->low,
            array_replace($data->close, [301 => $data->close[300] * 3]), $data->benchmark, $data->vols, $data->volOfVol, $data->skew);

        self::assertSame(HistoricalMarket::scale($data, 300), HistoricalMarket::scale($changed, 300));
    }

    public function testAnEarningsGapDoesNotInflateTheScale(): void
    {
        $data = HistoryFixture::repository()->load('AAPL');
        $close = $data->close;
        for ($i = 280; $i < \count($close); ++$i) {
            $close[$i] *= 1.2;
        }
        $gapped = new \App\History\ScenarioData($data->symbol, $data->dates, $data->open, $data->high, $data->low, $close, $data->benchmark, $data->vols, $data->volOfVol, $data->skew);

        self::assertEqualsWithDelta(HistoricalMarket::scale($data, 300), HistoricalMarket::scale($gapped, 300), 0.1 * HistoricalMarket::scale($data, 300));
    }

    public function testSkewAndSmileStayWithinTheSsviLimits(): void
    {
        foreach ([100.0, 125.0, 170.0, null] as $index) {
            foreach ([true, false] as $fund) {
                $rho = HistoricalMarket::skew($index, $fund);
                self::assertGreaterThanOrEqual(-0.9, $rho);
                self::assertLessThanOrEqual(-0.1, $rho);
                foreach ([50.0, 90.0, 200.0, null] as $vvix) {
                    self::assertLessThanOrEqual(2.0, HistoricalMarket::smile($vvix, $rho) * (1 + abs($rho)));
                }
            }
        }
        self::assertLessThan(HistoricalMarket::skew(125, false), HistoricalMarket::skew(125, true), 'an index fund has a steeper skew');
        self::assertLessThan(HistoricalMarket::skew(120, true), HistoricalMarket::skew(150, true), 'a higher SKEW gives a steeper skew');
    }
}

<?php

namespace App\Tests\History;

use App\History\HistoricalDataUnavailable;
use App\History\HistoricalMarket;
use App\History\ScenarioPicker;
use App\History\Universe;
use App\Market\Rng;
use App\Tests\Support\HistoryFixture;
use App\Tests\Support\HistoryResponses;
use PHPUnit\Framework\TestCase;

final class ScenarioPickerTest extends TestCase
{
    public function testTheSameSeedPicksTheSameScenario(): void
    {
        $picker = HistoryFixture::picker(HistoryFixture::repository());

        [$first] = $picker->pick(new Rng(5), 252, null);
        [$second] = $picker->pick(new Rng(5), 252, null);

        self::assertEquals($first, $second);
        self::assertArrayHasKey($first->symbol, Universe::SYMBOLS);
        self::assertSame(Universe::SYMBOLS[$first->symbol], $first->name);
    }

    public function testStartLeavesRoomForHistoryAndGame(): void
    {
        $picker = HistoryFixture::picker(HistoryFixture::repository());

        foreach (range(1, 10) as $seed) {
            [$scenario, $data] = $picker->pick(new Rng($seed), 252, 100);
            self::assertGreaterThanOrEqual(HistoricalMarket::SCALE_WINDOW + 252, $scenario->startIndex);
            self::assertLessThanOrEqual($data->count() - 1 - 100, $scenario->startIndex);
            self::assertSame($data->dates[$scenario->startIndex], $scenario->startDate);
        }
    }

    public function testACheapStartIsScaledByAPowerOfTen(): void
    {
        self::assertSame(100.0, ScenarioPicker::priceScale(0.69));
        self::assertSame(10.0, ScenarioPicker::priceScale(17.45));
        self::assertSame(10.0, ScenarioPicker::priceScale(5.0));
        self::assertSame(1.0, ScenarioPicker::priceScale(50.0));
        self::assertSame(1.0, ScenarioPicker::priceScale(250.0));

        $repository = HistoryFixture::repository(new HistoryResponses(0.01));
        [$scenario, $data] = HistoryFixture::picker($repository)->pick(new Rng(5), 252, null);
        $raw = $repository->load($scenario->symbol);

        self::assertGreaterThan(1.0, $scenario->priceScale);
        self::assertGreaterThanOrEqual(ScenarioPicker::MIN_PRICE, $data->close[$scenario->startIndex]);
        self::assertEqualsWithDelta($raw->close[10] * $scenario->priceScale, $data->close[10], 1e-9);
        self::assertEqualsWithDelta($raw->low[10] * $scenario->priceScale, $data->low[10], 1e-9);
        self::assertSame($raw->vols, $data->vols);
    }

    public function testRefusesAGameLongerThanTheData(): void
    {
        $this->expectException(HistoricalDataUnavailable::class);

        HistoryFixture::picker(HistoryFixture::repository())->pick(new Rng(1), 252, HistoryResponses::DAYS);
    }

    public function testStartRangeSkipsDaysWithoutAVolSurface(): void
    {
        $data = HistoryFixture::repository()->load('KO');
        $vols = $data->vols;
        for ($i = 0; $i < 200; ++$i) {
            $vols[$i] = [30 => $vols[$i][30]];
        }
        $partial = new \App\History\ScenarioData($data->symbol, $data->dates, $data->open, $data->high, $data->low, $data->close, $data->benchmark, $vols, $data->volOfVol, $data->skew);

        self::assertSame([200 + 251, $data->count() - 61], ScenarioPicker::startRange($partial, 252, 60));
    }
}

<?php

namespace App\Tests\History;

use App\History\HistoricalDataUnavailable;
use App\Tests\Support\HistoryFixture;
use App\Tests\Support\HistoryResponses;
use PHPUnit\Framework\TestCase;

final class HistoricalDataClientTest extends TestCase
{
    protected function tearDown(): void
    {
        HistoryResponses::$fail = false;
    }

    public function testReadsDailyBarsAndDropsDaysWithoutPrices(): void
    {
        $prices = HistoryFixture::client()->prices('AAPL');

        self::assertCount(HistoryResponses::DAYS, $prices);
        self::assertSame(HistoryResponses::FIRST_DATE, array_key_first($prices));
        [$open, $high, $low, $close] = $prices[HistoryResponses::FIRST_DATE];
        self::assertGreaterThanOrEqual(max($open, $close), $high);
        self::assertLessThanOrEqual(min($open, $close), $low);
    }

    public function testReadsCboeFilesWithOneOrFourPrices(): void
    {
        $client = HistoryFixture::client();

        $vix = $client->index('VIX');
        $skew = $client->index('SKEW');

        self::assertCount(HistoryResponses::DAYS, $vix);
        self::assertEqualsWithDelta(100 * sqrt(0.22 ** 2 + (HistoryResponses::variance(0) - 0.22 ** 2) * (1 - exp(-3 * 30 / 365)) / (3 * 30 / 365)), $vix[HistoryResponses::FIRST_DATE], 1e-4);
        self::assertEqualsWithDelta(125.0, $skew[HistoryResponses::FIRST_DATE], 1e-6);
    }

    public function testDownloadsOnce(): void
    {
        $responses = new HistoryResponses();
        $client = HistoryFixture::client($responses);

        $client->prices('KO');
        $client->prices('KO');

        self::assertCount(1, $responses->requests);
    }

    public function testReportsAFailedDownload(): void
    {
        HistoryResponses::$fail = true;

        $this->expectException(HistoricalDataUnavailable::class);
        $this->expectExceptionMessage('Could not download the data for VIX');

        HistoryFixture::client()->index('VIX');
    }
}

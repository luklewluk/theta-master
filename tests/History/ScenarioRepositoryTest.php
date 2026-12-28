<?php

namespace App\Tests\History;

use App\History\HistoricalDataUnavailable;
use App\History\ScenarioData;
use App\History\ScenarioRepository;
use App\Tests\Support\HistoryFixture;
use App\Tests\Support\HistoryResponses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class ScenarioRepositoryTest extends TestCase
{
    private const int WEEK = 604800;

    private MockClock $clock;
    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2027-01-06');
        $this->cache = new ArrayAdapter(self::WEEK, clock: $this->clock);
    }

    protected function tearDown(): void
    {
        HistoryResponses::$fail = false;
    }

    public function testAFailedDownloadUsesTheLastData(): void
    {
        $data = $this->load();
        $this->clock->sleep(self::WEEK + 1);
        HistoryResponses::$fail = true;

        self::assertEquals($data, $this->load());

        // The next try is an hour later, not a week.
        HistoryResponses::$fail = false;
        self::assertEquals($data, $this->load(new HistoryResponses(2.0)));
        $this->clock->sleep(3601);
        self::assertEqualsWithDelta(2 * $data->close[0], $this->load(new HistoryResponses(2.0))->close[0], 1e-6);
    }

    public function testTheLastDataOutlivesASession(): void
    {
        $data = $this->load();
        HistoryResponses::$fail = true;
        // A game can start a week after the download, and lasts 30 days.
        $this->clock->sleep(self::WEEK + 30 * 86400);

        self::assertEquals($data, $this->load());
    }

    public function testWithoutDataAFailedDownloadIsReported(): void
    {
        HistoryResponses::$fail = true;

        $this->expectException(HistoricalDataUnavailable::class);
        $this->load();
    }

    /** Each request has its own repository. */
    private function load(?HistoryResponses $responses = null): ScenarioData
    {
        return new ScenarioRepository(HistoryFixture::client($responses), $this->cache)->load('AAPL');
    }
}

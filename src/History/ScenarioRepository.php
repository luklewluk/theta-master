<?php

namespace App\History;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final class ScenarioRepository
{
    /** Longer than a session, so that a running game always has data. */
    private const int KEEP = 60 * 86400;
    private const int RETRY = 3600;

    /** @var array<string, ScenarioData> */
    private array $loaded = [];

    public function __construct(
        private readonly HistoricalDataClient $client,
        #[Target('cache.history')]
        private readonly CacheInterface $cache,
    ) {
    }

    public function load(string $symbol): ScenarioData
    {
        return $this->loaded[$symbol] ??= $this->cache->get('scenario.'.$symbol, function (ItemInterface $item) use ($symbol): ScenarioData {
            try {
                $data = $this->build($symbol);
            } catch (HistoricalDataUnavailable $exception) {
                $item->expiresAfter(self::RETRY);

                return $this->cache->get('last.'.$symbol, static fn (): never => throw $exception, 0);
            }

            // INF replaces the previous copy.
            return $this->cache->get('last.'.$symbol, static function (ItemInterface $last) use ($data): ScenarioData {
                $last->expiresAfter(self::KEEP);

                return $data;
            }, \INF);
        });
    }

    private function build(string $symbol): ScenarioData
    {
        $prices = $this->client->prices($symbol);
        $dates = array_keys($prices);
        $benchmark = self::carryForward($dates, array_map(static fn (array $bar): float => $bar[3], $this->client->prices(Universe::BENCHMARK)), 0);
        $volOfVol = self::carryForward($dates, $this->client->index(HistoricalDataClient::VOL_OF_VOL_INDEX));
        $skew = self::carryForward($dates, $this->client->index(HistoricalDataClient::SKEW_INDEX));

        $vols = array_fill(0, \count($dates), []);
        foreach (HistoricalDataClient::TERM_INDEXES as $days => $name) {
            foreach (self::carryForward($dates, $this->client->index($name)) as $i => $value) {
                if (null !== $value && $value > 0) {
                    $vols[$i][$days] = $value / 100;
                }
            }
        }

        return new ScenarioData(
            $symbol,
            $dates,
            array_column(array_values($prices), 0),
            array_column(array_values($prices), 1),
            array_column(array_values($prices), 2),
            array_column(array_values($prices), 3),
            $benchmark,
            $vols,
            $volOfVol,
            $skew,
        );
    }

    /**
     * Values of a series on each date: the last value published on or before it, for at most $maxAge days.
     *
     * @param list<string>          $dates  sorted
     * @param array<string, float>  $series sorted by date
     *
     * @return list<float|null>
     */
    private static function carryForward(array $dates, array $series, int $maxAge = 7): array
    {
        $keys = array_keys($series);
        $count = \count($keys);
        $j = -1;
        $values = [];
        foreach ($dates as $date) {
            while ($j + 1 < $count && $keys[$j + 1] <= $date) {
                ++$j;
            }
            $fresh = $j >= 0 && (new \DateTimeImmutable($keys[$j]))->diff(new \DateTimeImmutable($date))->days <= $maxAge;
            $values[] = $fresh ? $series[$keys[$j]] : null;
        }

        return $values;
    }
}

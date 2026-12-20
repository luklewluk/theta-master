<?php

namespace App\History;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Downloads daily prices from Yahoo's chart endpoint and volatility indexes from Cboe.
 * Results are cached by the `cache.history` pool.
 */
final class HistoricalDataClient
{
    /** Volatility indexes by maturity in calendar days. */
    public const array TERM_INDEXES = [9 => 'VIX9D', 30 => 'VIX', 93 => 'VIX3M', 182 => 'VIX6M', 365 => 'VIX1Y'];
    public const string VOL_OF_VOL_INDEX = 'VVIX';
    public const string SKEW_INDEX = 'SKEW';

    private const string FIRST_DATE = '2006-01-01';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Target('cache.history')]
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * Split-adjusted daily bars, oldest first.
     *
     * @return array<string, array{float, float, float, float}> open, high, low, close by Y-m-d date
     */
    public function prices(string $symbol): array
    {
        return $this->cache->get('prices.'.$symbol, function () use ($symbol): array {
            $url = \sprintf('https://query1.finance.yahoo.com/v8/finance/chart/%s?period1=%d&period2=%d&interval=1d', rawurlencode($symbol), strtotime(self::FIRST_DATE.' UTC'), time());
            $data = json_decode($this->download($url, $symbol), true);
            $result = $data['chart']['result'][0] ?? null;
            $quote = $result['indicators']['quote'][0] ?? null;
            if (!\is_array($result) || !\is_array($quote) || !\is_array($result['timestamp'] ?? null)) {
                throw new HistoricalDataUnavailable(\sprintf('The price data for %s has an unexpected format.', $symbol));
            }

            $zone = new \DateTimeZone('America/New_York');
            $bars = [];
            foreach ($result['timestamp'] as $i => $timestamp) {
                $bar = [$quote['open'][$i] ?? null, $quote['high'][$i] ?? null, $quote['low'][$i] ?? null, $quote['close'][$i] ?? null];
                if (\in_array(null, $bar, true)) {
                    continue;
                }
                $bars[(new \DateTimeImmutable('@'.$timestamp))->setTimezone($zone)->format('Y-m-d')] = array_map('floatval', $bar);
            }
            ksort($bars);

            return $bars;
        });
    }

    /**
     * Daily closes of a Cboe index, oldest first.
     *
     * @return array<string, float> by Y-m-d date
     */
    public function index(string $name): array
    {
        return $this->cache->get('index.'.$name, function () use ($name): array {
            $csv = $this->download(\sprintf('https://cdn.cboe.com/api/global/us_indices/daily_prices/%s_History.csv', $name), $name);
            $values = [];
            foreach (preg_split('/\R/', trim($csv)) as $line) {
                $fields = str_getcsv($line, escape: '');
                $date = \DateTimeImmutable::createFromFormat('!m/d/Y', $fields[0]);
                $value = end($fields);
                if (false === $date || !is_numeric($value)) {
                    continue;
                }
                $values[$date->format('Y-m-d')] = (float) $value;
            }
            if ([] === $values) {
                throw new HistoricalDataUnavailable(\sprintf('The %s data has an unexpected format.', $name));
            }
            ksort($values);

            return $values;
        });
    }

    private function download(string $url, string $what): string
    {
        try {
            return $this->httpClient->request('GET', $url, [
                'headers' => ['User-Agent' => 'Mozilla/5.0'],
                'timeout' => 20,
            ])->getContent();
        } catch (ExceptionInterface $exception) {
            throw new HistoricalDataUnavailable(\sprintf('Could not download the data for %s: %s', $what, $exception->getMessage()), previous: $exception);
        }
    }
}

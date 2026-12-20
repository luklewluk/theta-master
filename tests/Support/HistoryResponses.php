<?php

namespace App\Tests\Support;

use App\History\HistoricalDataClient;
use App\Market\Rng;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Synthetic Yahoo and Cboe responses, so that tests never use real market data.
 *
 * Every index follows IV²(T) = θ + (v − θ)·g(T) exactly, with a calm first part and a vol spike
 * (backwardation) from day {@see SPIKE_START}.
 */
final class HistoryResponses
{
    public const int DAYS = 700;
    public const string FIRST_DATE = '2007-01-03';
    public const int SPIKE_START = 450;
    public const float LONG_RUN_VOL = 0.22;

    public static bool $fail = false;

    /** @var list<string> */
    public array $requests = [];

    /**
     * @param float $priceFactor multiplies every price, to make a cheap stock
     */
    public function __construct(
        private readonly float $priceFactor = 1.0,
    ) {
    }

    public function __invoke(string $method, string $url): ResponseInterface
    {
        $this->requests[] = $url;
        if (self::$fail) {
            return new MockResponse('', ['http_code' => 500]);
        }
        if (preg_match('#/chart/([A-Z.]+)\?#', $url, $match)) {
            return new MockResponse($this->yahoo($match[1]));
        }
        if (preg_match('#/([A-Z0-9]+)_History\.csv$#', $url, $match)) {
            return new MockResponse(self::cboe($match[1]));
        }

        return new MockResponse('', ['http_code' => 404]);
    }

    /** @return list<string> */
    public static function dates(): array
    {
        $dates = [];
        $date = new \DateTimeImmutable(self::FIRST_DATE);
        while (\count($dates) < self::DAYS) {
            if ((int) $date->format('N') <= 5) {
                $dates[] = $date->format('Y-m-d');
            }
            $date = $date->modify('+1 day');
        }

        return $dates;
    }

    /** Instantaneous variance of the index on day $i. */
    public static function variance(int $i): float
    {
        $vol = $i >= self::SPIKE_START && $i < self::SPIKE_START + 40 ? 0.45 : 0.17 + 0.03 * sin($i / 30);

        return $vol ** 2;
    }

    private function yahoo(string $symbol): string
    {
        $rng = new Rng(crc32($symbol));
        $vol = 'SPY' === $symbol ? 0.18 : 0.3;
        $close = (50.0 + crc32($symbol) % 200) * $this->priceFactor;
        $timestamps = $quote = [];
        foreach (self::dates() as $i => $date) {
            $previous = $close;
            $close *= exp($vol / sqrt(252) * $rng->normal());
            $open = $previous * exp(0.2 * $vol / sqrt(252) * $rng->normal());
            $timestamps[] = (new \DateTimeImmutable($date.' 14:30:00 UTC'))->getTimestamp();
            $quote['open'][] = $open;
            $quote['high'][] = max($open, $close) * 1.005;
            $quote['low'][] = min($open, $close) * 0.995;
            $quote['close'][] = $close;
        }
        // Yahoo sometimes returns a day without prices.
        $timestamps[] = (new \DateTimeImmutable('2030-01-02 14:30:00 UTC'))->getTimestamp();
        foreach (['open', 'high', 'low', 'close'] as $field) {
            $quote[$field][] = null;
        }

        return json_encode(['chart' => ['result' => [['timestamp' => $timestamps, 'indicators' => ['quote' => [$quote]]]]]]);
    }

    private static function cboe(string $name): string
    {
        $days = array_search($name, HistoricalDataClient::TERM_INDEXES, true);
        $lines = [false === $days ? "DATE,{$name}" : 'DATE,OPEN,HIGH,LOW,CLOSE'];
        foreach (self::dates() as $i => $date) {
            $value = match (true) {
                HistoricalDataClient::VOL_OF_VOL_INDEX === $name => 90 + 20 * sin($i / 25),
                HistoricalDataClient::SKEW_INDEX === $name => 125 + 10 * sin($i / 60),
                default => 100 * self::termVol($i, $days),
            };
            $day = \DateTimeImmutable::createFromFormat('Y-m-d', $date)->format('m/d/Y');
            $lines[] = false === $days ? \sprintf('%s,%.6f', $day, $value) : \sprintf('%s,%.6f,%.6f,%.6f,%.6f', $day, $value, $value, $value, $value);
        }

        return implode("\n", $lines)."\n";
    }

    private static function termVol(int $i, int $days): float
    {
        $t = $days / 365;
        $g = (1 - exp(-3.0 * $t)) / (3.0 * $t);
        $theta = self::LONG_RUN_VOL ** 2;

        return sqrt($theta + (self::variance($i) - $theta) * $g);
    }
}

<?php

namespace App\History;

use App\Market\Rng;

final class ScenarioPicker
{
    /** Days the game lasts at least, when no game length is set. */
    public const int MIN_DAYS = 60;

    /** Lowest start price. A cheaper stock, usually one with splits since, is scaled up. */
    public const float MIN_PRICE = 50.0;

    public function __construct(
        private readonly ScenarioRepository $repository,
    ) {
    }

    /**
     * Draws a stock, then a start day with $historyDays of complete days before it and $days after it.
     *
     * @return array{Scenario, ScenarioData}
     */
    public function pick(Rng $rng, int $historyDays, ?int $days): array
    {
        $symbols = array_keys(Universe::SYMBOLS);
        while ([] !== $symbols) {
            [$symbol] = array_splice($symbols, $rng->int(0, \count($symbols) - 1), 1);
            $data = $this->repository->load($symbol);
            $range = self::startRange($data, $historyDays, $days ?? self::MIN_DAYS);
            if (null !== $range) {
                $start = $rng->int($range[0], $range[1]);
                $scale = self::priceScale($data->close[$start]);

                return [new Scenario($symbol, Universe::SYMBOLS[$symbol], $start, $data->dates[$start], $scale), $data->scaled($scale)];
            }
        }

        throw new HistoricalDataUnavailable('No stock has enough history for a game of this length.');
    }

    /**
     * The smallest power of 10 that brings the start price to {@see MIN_PRICE}, as if the stock had not split.
     */
    public static function priceScale(float $close): float
    {
        return $close >= self::MIN_PRICE ? 1.0 : 10 ** ceil(log10(self::MIN_PRICE / $close));
    }

    /**
     * @return array{int, int}|null the first and last possible start index
     */
    public static function startRange(ScenarioData $data, int $historyDays, int $days): ?array
    {
        $firstComplete = $data->count();
        while ($firstComplete > 0 && $data->isComplete($firstComplete - 1)) {
            --$firstComplete;
        }
        // The first day of history needs a full window of returns before it for the volatility scale.
        $first = max($firstComplete, HistoricalMarket::SCALE_WINDOW + 1) + $historyDays - 1;
        $last = $data->count() - 1 - $days;

        return $first <= $last ? [$first, $last] : null;
    }
}

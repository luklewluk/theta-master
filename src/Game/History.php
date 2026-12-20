<?php

namespace App\Game;

use App\Market\DayBar;
use App\Market\VolSurface;

/**
 * One row per trading day, stored as columns: compact in the session and ready for charts.
 * Account columns are null before the game starts.
 */
final class History
{
    public const array ACCOUNT_FIELDS = ['netLiq', 'delta', 'gamma', 'theta', 'vega', 'margin'];
    /** Days to expiry of the ATM vols kept for the term structure chart. */
    public const array TENORS = [7, 30, 60, 90, 180, 365];

    /** @var list<string> */
    public array $date = [];
    /** @var list<float> */
    public array $open = [];
    /** @var list<float> */
    public array $high = [];
    /** @var list<float> */
    public array $low = [];
    /** @var list<float> */
    public array $close = [];
    /** @var list<float> */
    public array $iv30 = [];
    /** @var list<float> */
    public array $iv90 = [];
    /** @var list<float> */
    public array $rr25 = [];
    /** @var list<float> */
    public array $bf25 = [];
    /** @var list<list<float>> ATM vol at each of {@see TENORS} */
    public array $term = [];
    /** @var list<bool> */
    public array $earnings = [];
    /** @var list<float|null> */
    public array $netLiq = [];
    /** @var list<float|null> */
    public array $delta = [];
    /** @var list<float|null> */
    public array $gamma = [];
    /** @var list<float|null> */
    public array $theta = [];
    /** @var list<float|null> */
    public array $vega = [];
    /** @var list<float|null> */
    public array $margin = [];

    /**
     * @param array<string, float>|null $account values of {@see ACCOUNT_FIELDS}
     */
    public function record(DayBar $bar, VolSurface $surface, bool $earnings, ?array $account = null): void
    {
        $this->date[] = $bar->date->format('Y-m-d');
        $this->open[] = round($bar->open, 4);
        $this->high[] = round($bar->high, 4);
        $this->low[] = round($bar->low, 4);
        $this->close[] = round($bar->close, 4);
        $this->iv30[] = round($surface->atmVol(30 / 365), 5);
        $this->iv90[] = round($surface->atmVol(90 / 365), 5);
        $this->rr25[] = round($surface->riskReversal25(30 / 365), 5);
        $this->bf25[] = round($surface->butterfly25(30 / 365), 5);
        $this->term[] = array_map(static fn (int $days): float => round($surface->atmVol($days / 365), 5), self::TENORS);
        $this->earnings[] = $earnings;
        foreach (self::ACCOUNT_FIELDS as $field) {
            $this->{$field}[] = null === $account ? null : round($account[$field], 4);
        }
    }

    /**
     * @param array<string, float> $account
     */
    public function setLastAccount(array $account): void
    {
        $last = \count($this->date) - 1;
        foreach (self::ACCOUNT_FIELDS as $field) {
            $this->{$field}[$last] = round($account[$field], 4);
        }
    }

    public function scalePrices(float $factor): void
    {
        foreach (['open', 'high', 'low', 'close'] as $column) {
            $this->{$column} = array_map(static fn (float $price): float => round($price * $factor, 4), $this->{$column});
        }
    }

    public function count(): int
    {
        return \count($this->date);
    }

    public function last(string $column, int $back = 0): mixed
    {
        return $this->{$column}[\count($this->date) - 1 - $back] ?? null;
    }

    /**
     * @return list<float>
     */
    public function returns(int $window): array
    {
        $closes = \array_slice($this->close, -($window + 1));
        $returns = [];
        for ($i = 1; $i < \count($closes); ++$i) {
            $returns[] = log($closes[$i] / $closes[$i - 1]);
        }

        return $returns;
    }

    /** Annualized close-to-close volatility. */
    public function historicalVol(int $window): ?float
    {
        $returns = $this->returns($window);
        if (\count($returns) < $window) {
            return null;
        }
        $mean = array_sum($returns) / \count($returns);
        $variance = array_sum(array_map(static fn (float $r): float => ($r - $mean) ** 2, $returns)) / (\count($returns) - 1);

        return sqrt($variance * 252);
    }

    /**
     * Sample skewness and excess kurtosis of daily returns.
     *
     * @return array{float, float}|null
     */
    public function moments(int $window): ?array
    {
        $returns = $this->returns($window);
        $n = \count($returns);
        if ($n < $window) {
            return null;
        }
        $mean = array_sum($returns) / $n;
        $m2 = $m3 = $m4 = 0.0;
        foreach ($returns as $r) {
            $d = $r - $mean;
            $m2 += $d ** 2;
            $m3 += $d ** 3;
            $m4 += $d ** 4;
        }
        $m2 /= $n;
        $m3 /= $n;
        $m4 /= $n;

        return [$m3 / $m2 ** 1.5, $m4 / $m2 ** 2 - 3];
    }

    /** Where today's IV30 sits between the 1-year low (0) and high (1). */
    public function ivRank(): float
    {
        $window = \array_slice($this->iv30, -252);
        $low = min($window);
        $high = max($window);

        return $high > $low ? (end($window) - $low) / ($high - $low) : 0.5;
    }

    /** Share of the last year's days with a lower IV30 than today. */
    public function ivPercentile(): float
    {
        $window = \array_slice($this->iv30, -252);
        $today = end($window);

        return \count(array_filter($window, static fn (float $iv): bool => $iv < $today)) / \count($window);
    }

    /**
     * Account values since the game started.
     *
     * @return list<float>
     */
    public function netLiquidations(): array
    {
        return array_values(array_filter($this->netLiq, static fn (?float $v): bool => null !== $v));
    }
}

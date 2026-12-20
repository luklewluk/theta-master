<?php

namespace App\Trading;

use App\Market\MarketSnapshot;
use App\Market\TradingCalendar;
use App\Pricing\OptionRight;

final class StrategyBuilder
{
    /**
     * @param int $width distance between strikes, in listed strike steps
     *
     * @return list<OrderLeg>
     */
    public static function build(Strategy $strategy, MarketSnapshot $market, \DateTimeImmutable $expiry, ?\DateTimeImmutable $backExpiry, ?float $center, int $width, int $quantity): array
    {
        $backExpiry ??= self::defaultBackExpiry($market, $expiry);
        $strikes = $market->strikes($expiry);
        $centerIndex = self::nearestIndex($strikes, $center ?? $market->spot());
        $width = max(1, $width);

        $legs = [];
        foreach ($strategy->legs() as [$ratio, $type, $offset, $slot]) {
            if ('S' === $type) {
                $legs[] = new OrderLeg(Contract::stock(), $ratio * $quantity);
                continue;
            }
            $strike = $strikes[max(0, min(\count($strikes) - 1, $centerIndex + $offset * $width))];
            $legExpiry = 'B' === $slot ? $backExpiry : $expiry;
            if ('B' === $slot) {
                $backStrikes = $market->strikes($legExpiry);
                $strike = $backStrikes[self::nearestIndex($backStrikes, $strike)];
            }
            $legs[] = new OrderLeg(Contract::option(OptionRight::from($type), $strike, $legExpiry), $ratio * $quantity);
        }

        return $legs;
    }

    /**
     * Closes the selected option positions and reopens them $expiryShift listed expiries
     * later and $strikeShift strike steps higher (negative: lower).
     *
     * @param list<string> $keys
     *
     * @return list<OrderLeg>
     */
    public static function roll(Portfolio $portfolio, MarketSnapshot $market, array $keys, int $expiryShift, int $strikeShift): array
    {
        $expiries = $market->expiries();
        $legs = [];
        foreach ($keys as $key) {
            $position = $portfolio->position($key);
            if (null === $position || $position->contract->isStock()) {
                continue;
            }
            $contract = $position->contract;
            $legs[] = new OrderLeg($contract, -$position->quantity);

            $index = 0;
            foreach ($expiries as $i => $date) {
                if ($date <= $contract->expiry) {
                    $index = $i + 1;
                }
            }
            $newExpiry = $expiries[max(0, min(\count($expiries) - 1, $index + $expiryShift - 1))];
            $strikes = $market->strikes($newExpiry);
            $strike = $strikes[max(0, min(\count($strikes) - 1, self::nearestIndex($strikes, $contract->strike) + $strikeShift))];
            $legs[] = new OrderLeg(Contract::option($contract->right, $strike, $newExpiry), $position->quantity);
        }

        return $legs;
    }

    public static function defaultBackExpiry(MarketSnapshot $market, \DateTimeImmutable $front): \DateTimeImmutable
    {
        $expiries = $market->expiries();
        foreach ($expiries as $date) {
            if (TradingCalendar::calendarDays($front, $date) >= 28) {
                return $date;
            }
        }

        return end($expiries);
    }

    /**
     * @param list<float> $strikes
     */
    private static function nearestIndex(array $strikes, float $target): int
    {
        $best = 0;
        foreach ($strikes as $i => $strike) {
            if (abs($strike - $target) < abs($strikes[$best] - $target)) {
                $best = $i;
            }
        }

        return $best;
    }
}

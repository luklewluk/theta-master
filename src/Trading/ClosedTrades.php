<?php

namespace App\Trading;

/**
 * P&L of whole trades. A trade is everything that one order opened, and it is closed when nothing of it is open.
 * Shares from an exercise or an assignment stay in the trade of the option.
 */
final class ClosedTrades
{
    /**
     * @param list<Fill> $fills
     *
     * @return list<float> P&L after commissions of each closed trade
     */
    public static function pnl(array $fills): array
    {
        // Open lots by contract, oldest first: trade, signed quantity and price.
        $lots = [];
        $pnl = [];
        // The shares each trade gets or delivers for the options that the previous fill settled.
        $settled = [];
        foreach ($fills as $fill) {
            $key = $fill->contract->key();
            $sign = $fill->quantity <=> 0;
            $commission = $fill->commission / abs($fill->quantity);
            $delivery = $fill->contract->isStock() && \in_array($fill->kind, [FillKind::Exercise, FillKind::Assignment], true);
            $parts = $delivery ? $settled : [[$fill->orderId ?? 0, abs($fill->quantity)]];
            $settled = [];
            foreach ($parts as [$trade, $units]) {
                while ($units > 0) {
                    $oldest = array_key_first($lots[$key] ?? []);
                    if (null === $oldest || $lots[$key][$oldest][1] * $sign > 0) {
                        $lots[$key][] = [$trade, $sign * $units, $fill->price];
                        $pnl[$trade] = ($pnl[$trade] ?? 0.0) - $commission * $units;
                        break;
                    }
                    [$owner, $open, $price] = $lots[$key][$oldest];
                    $closed = min($units, abs($open));
                    $pnl[$owner] -= $sign * $closed * ($fill->price - $price) * $fill->contract->multiplier() + $commission * $closed;
                    $settled[] = [$owner, $closed * Contract::MULTIPLIER];
                    $units -= $closed;
                    $lots[$key][$oldest][1] += $sign * $closed;
                    if (0 === $lots[$key][$oldest][1]) {
                        unset($lots[$key][$oldest]);
                    }
                }
            }
        }

        foreach ($lots as $open) {
            foreach ($open as [$trade]) {
                unset($pnl[$trade]);
            }
        }

        return array_values($pnl);
    }
}

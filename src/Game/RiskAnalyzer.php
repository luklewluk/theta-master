<?php

namespace App\Game;

use App\Market\MarketSnapshot;
use App\Market\TradingCalendar;
use App\Pricing\Greeks;
use App\Pricing\Math\Normal;
use App\Trading\Contract;
use App\Trading\OrderExecutor;
use App\Trading\OrderLeg;

/**
 * P&L curves and risk figures of an order, of the portfolio, or of both together.
 * Scenarios keep each option's implied vol (sticky strike), shifted by $volShift.
 */
final class RiskAnalyzer
{
    private const int CURVE_POINTS = 61;
    private const int PROBABILITY_POINTS = 161;

    /**
     * @param list<OrderLeg> $legs
     *
     * @return array<string, mixed>
     */
    public static function analyze(Game $game, array $legs, bool $includePortfolio, int $daysForward, float $volShift): array
    {
        $market = $game->snapshot();
        $book = [];
        $commission = 0.0;
        $legViews = [];
        $orderGreeks = new Greeks();

        $preview = [] === $legs ? null : OrderExecutor::preview($game->portfolio, $market, $game->commissions(), $legs);
        foreach ($preview->fills ?? [] as $fill) {
            $contract = $fill['leg']->contract;
            $units = $fill['leg']->quantity * $contract->multiplier();
            $quote = $market->quote($contract, true);
            $scaled = $quote->greeks->scale($units);
            $orderGreeks = $orderGreeks->add($scaled);
            $commission += $fill['commission'];
            $book[] = [$contract, $units, $fill['price'], $quote->iv];
            $legViews[] = [
                'contract' => $contract->key(),
                'label' => $contract->label($game->ticker),
                'quantity' => $fill['leg']->quantity,
                'bid' => $quote->bid,
                'ask' => $quote->ask,
                'mid' => $quote->mid,
                'iv' => $quote->iv,
                'fillPrice' => $fill['price'],
                'greeks' => $quote->greeks->toArray(),
                'positionGreeks' => $scaled->toArray(),
            ];
        }

        $portfolioGreeks = new Greeks();
        if ($includePortfolio) {
            foreach (PortfolioRisk::positions($game->portfolio, $market) as $view) {
                $portfolioGreeks = $portfolioGreeks->add($view->greeks);
                $book[] = [$view->position->contract, $view->position->quantity * $view->position->contract->multiplier(), $view->quote->mid, $view->quote->iv];
            }
        }

        return [
            'legs' => $legViews,
            'order' => null === $preview ? null : [
                'netCash' => $preview->netCash,
                'commission' => $preview->commission,
                'marginBefore' => $preview->marginBefore,
                'marginAfter' => $preview->marginAfter,
                'buyingPowerAfter' => $preview->buyingPowerAfter(),
                'rejection' => $preview->rejection,
            ],
            'greeks' => [
                'order' => $orderGreeks->toArray(),
                'portfolio' => $portfolioGreeks->toArray(),
                'combined' => $orderGreeks->add($portfolioGreeks)->toArray(),
            ],
        ] + self::curves($market, $book, $commission, $daysForward, $volShift / 100);
    }

    /**
     * @param list<array{Contract, int, float, float}> $book contract, units, entry price, implied vol
     *
     * @return array<string, mixed>
     */
    private static function curves(MarketSnapshot $market, array $book, float $commission, int $daysForward, float $volShift): array
    {
        if ([] === $book) {
            return ['curve' => null, 'stats' => null];
        }

        $spot = $market->spot();
        $expiry = null;
        $strikes = [];
        foreach ($book as [$contract]) {
            if (!$contract->isStock()) {
                $strikes[] = $contract->strike;
            }
            if (!$contract->isStock() && (null === $expiry || $contract->expiry < $expiry)) {
                $expiry = $contract->expiry;
            }
        }
        $expiryDays = null === $expiry ? 0 : TradingCalendar::calendarDays($market->state->date, $expiry);
        $daysForward = min(max(0, $daysForward), $expiryDays);
        $horizon = max($expiryDays, 7) / 365;
        $range = min(0.6, max(0.1, 2.5 * $market->surface->atmVol($horizon) * sqrt($horizon)));

        $pnl = static function (float $price, int $days, float $shift) use ($market, $book, $commission, $spot): float {
            $total = -$commission;
            foreach ($book as [$contract, $units, $entry, $iv]) {
                $total += $units * ($market->value($contract, $price / $spot, 1.0, $days, max(0.01, $iv + $shift)) - $entry);
            }

            return $total;
        };

        $spots = $today = $forward = $atExpiry = [];
        for ($i = 0; $i < self::CURVE_POINTS; ++$i) {
            $price = $spot * (1 - $range + 2 * $range * $i / (self::CURVE_POINTS - 1));
            $spots[] = round($price, 4);
            $today[] = round($pnl($price, 0, $volShift), 2);
            if ($daysForward > 0) {
                $forward[] = round($pnl($price, $daysForward, $volShift), 2);
            }
            $atExpiry[] = round($pnl($price, $expiryDays, $volShift), 2);
        }

        return [
            'curve' => [
                'spot' => $spot,
                'spots' => $spots,
                'today' => $today,
                'forward' => $daysForward > 0 ? $forward : null,
                'expiry' => null === $expiry ? null : $atExpiry,
                'expiryDate' => $expiry?->format('Y-m-d'),
                'forwardDate' => $daysForward > 0 ? $market->state->date->modify("+$daysForward days")->format('Y-m-d') : null,
            ],
            'stats' => self::stats($market, $pnl, $strikes, $expiryDays, $volShift),
        ];
    }

    /**
     * Max profit and loss, breakevens and probability of profit at the first expiry.
     *
     * @param callable(float, int, float): float $pnl
     * @param list<float>                        $strikes the P&L at expiry has its corners there
     *
     * @return array<string, mixed>
     */
    private static function stats(MarketSnapshot $market, callable $pnl, array $strikes, int $days, float $volShift): array
    {
        $spot = $market->spot();
        $t = max($days, 1) / 365;
        $vol = $market->surface->atmVol($t) + $volShift;
        $drift = ($market->params->riskFreeRate - $market->params->dividendYield - $vol * $vol / 2) * $t;
        $sd = $vol * sqrt($t);

        // Log-spaced grid over +-6 standard deviations for breakevens and probability.
        $prices = $values = [];
        $probability = 0.0;
        for ($i = 0; $i < self::PROBABILITY_POINTS; ++$i) {
            $z = -6 + 12 * $i / (self::PROBABILITY_POINTS - 1);
            $prices[] = $price = $spot * exp($drift + $sd * $z);
            $values[] = $value = $pnl($price, $days, $volShift);
            if ($value > 0) {
                $probability += Normal::pdf($z) * 12 / (self::PROBABILITY_POINTS - 1);
            }
        }

        $breakevens = [];
        for ($i = 1; $i < \count($values); ++$i) {
            if (($values[$i - 1] < 0) !== ($values[$i] < 0)) {
                $w = $values[$i - 1] / ($values[$i - 1] - $values[$i]);
                $breakevens[] = round($prices[$i - 1] + $w * ($prices[$i] - $prices[$i - 1]), 2);
            }
        }

        $extremes = array_merge($values, array_map(static fn (float $price): float => $pnl($price, $days, $volShift), [$spot * 1e-4, ...$strikes, $spot * 4]));
        $far = $pnl($spot * 8, $days, $volShift);
        $farther = $pnl($spot * 16, $days, $volShift);
        $max = max($extremes);
        $min = min($extremes);

        return [
            'maxProfit' => $farther > $far + 1 ? null : round($max, 2),
            'maxLoss' => $farther < $far - 1 ? null : round($min, 2),
            'breakevens' => $breakevens,
            'probabilityOfProfit' => min(1.0, $probability),
        ];
    }
}

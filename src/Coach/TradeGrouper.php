<?php

namespace App\Coach;

use App\Game\PositionView;
use App\Market\MarketSnapshot;
use App\Market\TradingCalendar;
use App\Pricing\OptionRight;
use App\Trading\Contract;

final class TradeGrouper
{
    /**
     * @param list<PositionView> $views
     *
     * @return list<Trade>
     */
    public static function group(array $views, MarketSnapshot $market): array
    {
        $shares = null;
        $byExpiry = [];
        foreach ($views as $view) {
            if ($view->position->contract->isStock()) {
                $shares = $view;
            } else {
                $byExpiry[$view->position->contract->expiry->format('Y-m-d')][] = $view;
            }
        }
        ksort($byExpiry);

        $groups = [];
        $dates = array_keys($byExpiry);
        $merged = [];
        foreach ($dates as $i => $date) {
            if (isset($merged[$date])) {
                continue;
            }
            $group = $byExpiry[$date];
            $timeSpread = false;
            foreach (OptionRight::cases() as $right) {
                if (self::net($group, $right) >= 0) {
                    continue;
                }
                // Uncovered shorts with longs of the same right in later expiries: a calendar or a diagonal.
                foreach (\array_slice($dates, $i + 1) as $later) {
                    if (self::net($group, $right) >= 0) {
                        break;
                    }
                    if (!isset($merged[$later]) && self::net($byExpiry[$later], $right) > 0) {
                        $group = array_merge($group, $byExpiry[$later]);
                        $merged[$later] = true;
                        $timeSpread = true;
                    }
                }
            }
            $groups[] = [$group, $timeSpread, null];
        }

        if (null !== $shares) {
            $quantity = $shares->position->quantity;
            $covered = $quantity > 0 ? OptionRight::Call : OptionRight::Put;
            foreach ($groups as $i => [$group]) {
                if (abs($quantity) >= Contract::MULTIPLIER && self::net($group, $covered) < 0) {
                    $groups[$i][2] = $shares;
                    $shares = null;
                    break;
                }
            }
            if (null !== $shares) {
                $groups[] = [[], false, $shares];
            }
        }

        return array_map(static fn (array $group): Trade => self::trade($group[0], $group[1], $group[2], $market), $groups);
    }

    /**
     * Worst loss at expiry, or null when it is unbounded (more short calls than long calls).
     * Options of a later expiry count at intrinsic value: an American option is never worth less.
     *
     * @param list<array{Contract, int}> $legs contracts and signed quantities
     */
    public static function maxLoss(array $legs, float $openCash): ?float
    {
        if (self::netCalls($legs) < 0) {
            return null;
        }

        return -min(0.0, ...self::payoffs($legs, $openCash));
    }

    /**
     * Best profit at expiry of options of one expiry, or null when it is unbounded (more long calls than short calls).
     *
     * @param list<array{Contract, int}> $legs contracts and signed quantities
     */
    public static function maxProfit(array $legs, float $openCash): ?float
    {
        if (self::netCalls($legs) > 0) {
            return null;
        }

        return max(self::payoffs($legs, $openCash));
    }

    /**
     * Best P&L of a time spread at its first expiry, estimated at today's implied volatility, or null when it has more
     * longs than shorts. Between the strikes the P&L of the later longs is convex, so the peak is at a strike.
     *
     * @param list<PositionView> $options
     */
    private static function peak(array $options, float $openCash, \DateTimeImmutable $expiry, MarketSnapshot $market): ?float
    {
        if (self::net($options, OptionRight::Call) > 0 || self::net($options, OptionRight::Put) > 0) {
            return null;
        }

        $days = TradingCalendar::calendarDays($market->state->date, $expiry);
        $peak = -\INF;
        foreach (array_unique(array_map(static fn (PositionView $view): float => $view->position->contract->strike, $options)) as $strike) {
            $pnl = $openCash;
            foreach ($options as $view) {
                $pnl += $view->position->quantity * Contract::MULTIPLIER * $market->value($view->position->contract, $strike / $market->spot(), 1.0, $days);
            }
            $peak = max($peak, $pnl);
        }

        return $peak;
    }

    /**
     * @param list<array{Contract, int}> $legs
     */
    private static function netCalls(array $legs): int
    {
        $net = 0;
        foreach ($legs as [$contract, $quantity]) {
            if (OptionRight::Call === $contract->right) {
                $net += $quantity;
            }
        }

        return $net;
    }

    /**
     * Payoffs at expiry at zero, at each strike and at twice the top strike: the payoff is linear between them.
     *
     * @param list<array{Contract, int}> $legs
     *
     * @return non-empty-list<float>
     */
    private static function payoffs(array $legs, float $openCash): array
    {
        $prices = [0.0];
        foreach ($legs as [$contract]) {
            $prices[] = $contract->strike;
        }
        $prices[] = 2 * max($prices);

        $payoffs = [];
        foreach ($prices as $price) {
            $payoff = $openCash;
            foreach ($legs as [$contract, $quantity]) {
                $payoff += $quantity * $contract->multiplier() * $contract->intrinsic($price);
            }
            $payoffs[] = $payoff;
        }

        return $payoffs;
    }

    /**
     * @param list<PositionView> $options
     */
    private static function trade(array $options, bool $timeSpread, ?PositionView $shares, MarketSnapshot $market): Trade
    {
        $openCash = $closeCash = 0.0;
        $expiry = null;
        foreach ($options as $view) {
            $position = $view->position;
            $openCash -= $position->quantity * $position->averagePrice * Contract::MULTIPLIER;
            $closeCash += $position->quantity * $view->quote->fillPrice(-$position->quantity) * Contract::MULTIPLIER;
            $expiry = null === $expiry || $position->contract->expiry < $expiry ? $position->contract->expiry : $expiry;
        }

        $shareQuantity = $shares?->position->quantity ?? 0;
        $uncovered = array_values(array_filter(OptionRight::cases(), static fn (OptionRight $right): bool => self::uncovered($options, $right, max(0, intdiv(OptionRight::Call === $right ? $shareQuantity : -$shareQuantity, Contract::MULTIPLIER)))));

        $legs = array_map(static fn (PositionView $view): array => [$view->position->contract, $view->position->quantity], $options);
        $maxLoss = null;
        if ([] === $uncovered && null === $shares && [] !== $options) {
            // Shorts of two expiries can both lose, at different prices of the stock.
            $shortExpiries = array_unique(array_map(static fn (array $leg): string => $leg[0]->expiry->format('Y-m-d'), array_filter($legs, static fn (array $leg): bool => $leg[1] < 0)));
            $maxLoss = \count($shortExpiries) > 1 ? null : self::maxLoss($legs, $openCash);
        }
        $maxProfit = null;
        if (null === $shares && [] !== $options) {
            $maxProfit = $timeSpread ? ([] === $uncovered ? self::peak($options, $openCash, $expiry, $market) : null) : self::maxProfit($legs, $openCash);
        }

        return new Trade(
            self::label($options, $shareQuantity, $timeSpread, $openCash),
            $options,
            $shares,
            $expiry,
            null === $expiry ? 0 : TradingCalendar::calendarDays($market->state->date, $expiry),
            $openCash,
            $closeCash,
            $maxLoss,
            [] !== $uncovered,
            $timeSpread,
            $maxProfit,
            $uncovered,
        );
    }

    /**
     * @param list<PositionView> $options
     */
    private static function net(array $options, OptionRight $right): int
    {
        $net = 0;
        foreach ($options as $view) {
            if ($view->position->contract->right === $right) {
                $net += $view->position->quantity;
            }
        }

        return $net;
    }

    /**
     * Whether a short option has no long option or shares behind it. A long option covers until it expires.
     *
     * @param list<PositionView> $options
     */
    private static function uncovered(array $options, OptionRight $right, int $coveredByShares): bool
    {
        $byExpiry = [];
        foreach ($options as $view) {
            $byExpiry[$view->position->contract->expiry->format('Y-m-d')][] = $view;
        }
        krsort($byExpiry);
        $net = $coveredByShares;
        foreach ($byExpiry as $group) {
            $net += self::net($group, $right);
            if ($net < 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<PositionView> $options
     */
    private static function label(array $options, int $shares, bool $timeSpread, float $openCash): string
    {
        if ([] === $options) {
            return 'Shares';
        }

        $strikes = [];
        $counts = [];
        foreach ($options as $view) {
            $contract = $view->position->contract;
            $kind = $contract->right->value.($view->position->quantity < 0 ? 'S' : 'L');
            $strikes[$kind][] = $contract->strike;
            $counts[$kind] = ($counts[$kind] ?? 0) + abs($view->position->quantity);
        }
        $has = static fn (string ...$kinds): bool => \count($kinds) === \count($strikes) && [] === array_diff($kinds, array_keys($strikes));
        $one = static fn (string $kind): bool => 1 === \count($strikes[$kind] ?? []);

        if ($timeSpread) {
            $rights = array_unique(array_map(static fn (PositionView $view): string => $view->position->contract->right->value, $options));
            $name = 1 === \count(array_unique(array_merge(...array_values($strikes)))) ? 'calendar' : 'diagonal';

            return 1 === \count($rights) ? (OptionRight::Call->value === reset($rights) ? 'Call ' : 'Put ').$name : 'Double '.$name;
        }
        if ($shares > 0 && isset($strikes['CS']) && !isset($strikes['PS']) && !isset($strikes['CL'])) {
            return isset($strikes['PL']) ? 'Collar' : 'Covered call';
        }
        if ($shares < 0 && $has('PS')) {
            return 'Covered put';
        }
        if ($shares > 0 && $has('PS', 'CS')) {
            return 'Covered strangle';
        }

        return match (true) {
            $has('PS') => 'Short put',
            $has('CS') => 'Short call',
            $has('PL') => 'Long put',
            $has('CL') => 'Long call',
            $has('PS', 'CS') && $one('PS') && $one('CS') && $strikes['PS'][0] > $strikes['CS'][0] => 'Inverted strangle',
            $has('PS', 'CS') => $strikes['PS'] === $strikes['CS'] ? 'Short straddle' : 'Short strangle',
            $has('PL', 'CL') => $strikes['PL'] === $strikes['CL'] ? 'Long straddle' : 'Long strangle',
            $has('PS', 'PL') && $one('PS') && $one('PL') => self::vertical('Put', $counts['PS'], $counts['PL'], $openCash),
            $has('CS', 'CL') && $one('CS') && $one('CL') => self::vertical('Call', $counts['CS'], $counts['CL'], $openCash),
            $has('PS', 'PL') && $one('PS') && 2 === \count($strikes['PL']) && $counts['PS'] === $counts['PL'] => self::butterfly('Put', $strikes['PS'][0], $strikes['PL']),
            $has('CS', 'CL') && $one('CS') && 2 === \count($strikes['CL']) && $counts['CS'] === $counts['CL'] => self::butterfly('Call', $strikes['CS'][0], $strikes['CL']),
            $has('PS', 'PL', 'CS', 'CL') && $one('PS') && $one('CS') => $strikes['PS'] === $strikes['CS'] ? 'Iron butterfly' : 'Iron condor',
            $has('PS', 'CS', 'CL') => 'Jade lizard',
            $has('CS', 'PS', 'PL') => 'Reverse jade lizard',
            default => 'Custom',
        };
    }

    private static function vertical(string $right, int $shorts, int $longs, float $openCash): string
    {
        return match (true) {
            $shorts > $longs => $right.' ratio spread',
            $shorts < $longs => $right.' backspread',
            default => $right.($openCash > 0 ? ' credit spread' : ' debit spread'),
        };
    }

    /**
     * @param list<float> $longs the two long strikes
     */
    private static function butterfly(string $right, float $short, array $longs): string
    {
        sort($longs);
        if ($short <= $longs[0] || $short >= $longs[1]) {
            return 'Custom';
        }

        return abs(($short - $longs[0]) - ($longs[1] - $short)) < 0.005 ? $right.' butterfly' : $right.' broken wing butterfly';
    }
}

<?php

namespace App\Coach;

use App\Game\Direction;
use App\Game\Game;
use App\Game\PortfolioRisk;
use App\Game\PositionView;
use App\Game\TradingGoal;
use App\Market\MarketSnapshot;
use App\Market\TradingCalendar;
use App\Pricing\OptionRight;
use App\Trading\Contract;
use App\Trading\MarginCalculator;
use App\Trading\OrderLeg;
use App\Trading\Position;
use App\Trading\StrategyBuilder;

/**
 * Trade management advice, following the mechanics tastytrade teaches for selling premium:
 * open at about 45 DTE, take profit at 50%, manage at 21 DTE, roll for a credit and never for
 * a debit, and size buying power usage by implied volatility.
 */
final class Coach
{
    public const int ENTRY_DTE = 45;
    public const int MANAGE_DTE = 21;
    public const int EXPIRY_DTE = 5;
    public const float PROFIT_TARGET = 0.50;
    /** Straddles, iron butterflies and time spreads move less before they are worth taking. */
    public const float SHORT_PROFIT_TARGET = 0.25;
    public const float LOSS_MULTIPLE = 2.0;
    public const float TESTED_DELTA = 0.40;
    public const float THETA_GUIDE_LOW = 0.001;
    public const float THETA_GUIDE_HIGH = 0.003;
    public const float THETA_MAX = 0.005;
    /** Margin of one undefined-risk idea, as a fraction of net liq. */
    public const float UNDEFINED_SIZE = 0.05;
    /** Worst loss of one defined-risk idea, as a fraction of net liq. */
    public const float DEFINED_SIZE = 0.03;
    public const float WING = 0.05;
    public const float WIDE_WING = 0.10;
    public const float IDEA_IV_RANK = 0.30;
    /** IV rank from which a neutral plan also sells at the money: a straddle or an iron butterfly. */
    public const float HIGH_IV_RANK = 0.50;
    /** Front-month delta of the strike of a calendar that leans with the plan: out of the money, but within reach. */
    public const float CALENDAR_LEAN_DELTA = 0.35;
    /** Delta of the call sold above the put when the goal is the stock: it earns like an income trade. */
    public const float ACQUIRE_CALL_DELTA = 0.16;

    /** Trades whose max profit needs the stock pinned at the short strike: they take profit at SHORT_PROFIT_TARGET. */
    private const array PINNED = ['Short straddle', 'Iron butterfly', 'Put ratio spread', 'Call ratio spread', 'Put butterfly', 'Call butterfly', 'Put broken wing butterfly', 'Call broken wing butterfly'];

    private readonly float $target;
    private readonly \DateTimeImmutable $entryExpiry;

    private function __construct(
        private readonly Game $game,
        private readonly MarketSnapshot $market,
        private readonly float $netLiq,
        private readonly float $margin,
    ) {
        $this->target = $game->targetDelta();
        $this->entryExpiry = StrikeFinder::expiryNear($market, self::ENTRY_DTE);
    }

    /**
     * @param list<PositionView> $views
     */
    public static function review(Game $game, MarketSnapshot $market, array $views, float $netLiq, float $margin): CoachReport
    {
        $coach = new self($game, $market, $netLiq, $margin);
        $trades = TradeGrouper::group($views, $market);

        $items = [$coach->portfolio($trades, $views)];
        foreach ($trades as $trade) {
            $items[] = $coach->trade($trade);
        }
        $ideas = $coach->ideas($views);
        if (null !== $ideas) {
            $items[] = $ideas;
        }

        return new CoachReport($items);
    }

    /**
     * Buying power usage allowed for the IV rank. The original rule scales with the VIX; with one stock, its IV rank stands in.
     */
    public static function usageLimit(float $ivRank): float
    {
        return match (true) {
            $ivRank < 0.25 => 0.25,
            $ivRank < 0.50 => 0.35,
            default => 0.50,
        };
    }

    // Portfolio

    /**
     * @param list<Trade>        $trades
     * @param list<PositionView> $views
     */
    private function portfolio(array $trades, array $views): Advice
    {
        $totals = PortfolioRisk::totals($views);
        $ivRank = $this->game->history->ivRank();
        $limit = self::usageLimit($ivRank);
        $usage = $this->usage();
        $deltaPct = $this->deltaPct($views);
        [$low, $high] = $this->band();
        $thetaPct = $this->netLiq > 0 ? $totals->theta / $this->netLiq : 0.0;

        $findings = [];
        if (null !== $this->game->marginCallDay || $this->netLiq - $this->margin < 0) {
            $findings[] = [Flag::Red, 'Margin call: the requirement is above net liquidation. Reduce risk before the next close.', $this->closeLargest($trades)];
        } elseif ($usage > $limit) {
            $findings[] = [
                $usage > $limit + 0.15 ? Flag::Red : Flag::Yellow,
                \sprintf('Buying power usage is %s, above the %s limit for an IV rank of %d.', self::pct($usage), self::pct($limit), round($ivRank * 100)),
                $this->closeLargest($trades),
            ];
        }
        if ($deltaPct < $low || $deltaPct > $high) {
            $width = $high - $low;
            $findings[] = [
                $deltaPct < $low - $width || $deltaPct > $high + $width ? Flag::Red : Flag::Yellow,
                \sprintf('Delta is %s of net liq, outside the %s band (%s to %s).', self::pct($deltaPct, true), strtolower($this->game->direction->label()), self::pct($low, true), self::pct($high, true)),
                $this->rebalance($trades, $views, $deltaPct),
            ];
        }
        if ($thetaPct > self::THETA_MAX) {
            $findings[] = [Flag::Yellow, \sprintf('Theta is %s of net liq a day: too much short gamma for the account.', self::pct($thetaPct, decimals: 2)), $this->closeLargest($trades)];
        }
        if ([] === $findings) {
            $findings[] = [Flag::Green, 'Buying power, delta and theta fit the plan.', []];
        }

        return $this->advice('Portfolio', $findings, [
            'Buying power used' => \sprintf('%s of %s', self::pct($usage), self::pct($limit)),
            'Delta' => \sprintf('%s of net liq (%s to %s)', self::pct($deltaPct, true), self::pct($low, true), self::pct($high, true)),
            'Theta' => \sprintf('%s a day (guide %s to %s)', self::pct($thetaPct, decimals: 2), self::pct(self::THETA_GUIDE_LOW, decimals: 1), self::pct(self::THETA_GUIDE_HIGH, decimals: 1)),
            'IV rank' => (string) round($ivRank * 100),
        ]);
    }

    /**
     * @param list<Trade> $trades
     *
     * @return list<Suggestion>
     */
    private function closeLargest(array $trades): array
    {
        $margins = [];
        foreach ($trades as $i => $trade) {
            if ([] !== $trade->options) {
                $margins[$i] = MarginCalculator::requirement(array_map(static fn (PositionView $view): Position => $view->position, $trade->options), $this->market);
            }
        }
        arsort($margins);
        $largest = array_slice(array_keys($margins), 0, 2);
        if ([] === $largest) {
            return [];
        }

        $suggestions = [Suggestion::order(Stance::Neutral, \sprintf('Close the %s, which uses the most buying power', $this->name($trades[$largest[0]])), $this->closeLegs($trades[$largest[0]]), $this->market)];
        if (isset($largest[1])) {
            $suggestions[] = Suggestion::order(Stance::Defensive, \sprintf('Close the %s and the %s', $this->name($trades[$largest[0]]), $this->name($trades[$largest[1]])), array_merge($this->closeLegs($trades[$largest[0]]), $this->closeLegs($trades[$largest[1]])), $this->market);
        }

        return $suggestions;
    }

    /**
     * @param list<Trade>        $trades
     * @param list<PositionView> $views
     *
     * @return list<Suggestion>
     */
    private function rebalance(array $trades, array $views, float $deltaPct): array
    {
        [$low, $high] = $this->band();
        $spot = $this->market->spot();
        $suggestions = [];

        // Too long: sell calls closer; too short: sell puts closer. Only naked shorts of a two-sided trade.
        $right = $deltaPct > $high ? OptionRight::Call : OptionRight::Put;
        foreach ($trades as $trade) {
            // Matching the deltas of an inverted strangle would undo or deepen the inversion.
            if ([] !== $trade->shorts(OptionRight::Call) && [] !== $trade->shorts(OptionRight::Put) && [] === $trade->longs() && 'Inverted strangle' !== $trade->label) {
                $other = $trade->shorts(OptionRight::Call === $right ? OptionRight::Put : OptionRight::Call)[0];
                $legs = $this->moveShorts($trade->shorts($right), $trade->expiry, min(abs($other->quote->greeks->delta), 0.50));
                if (null !== $legs) {
                    $suggestions[] = Suggestion::order(Stance::Aggressive, \sprintf('Roll the %s side of the %s closer, to the delta of the other side', OptionRight::Call === $right ? 'call' : 'put', strtolower($trade->label)), $legs, $this->market);
                }
                break;
            }
        }

        $edge = $deltaPct > $high ? $high : $low;
        foreach ([[Stance::Neutral, $edge, 'back to the band edge'], [Stance::Defensive, ($low + $high) / 2, 'to the middle of the band']] as [$stance, $goal, $text]) {
            $shares = (int) round(($goal - $deltaPct) * $this->netLiq / $spot);
            if (0 !== $shares) {
                $suggestions[] = Suggestion::order($stance, \sprintf('%s %d shares to bring delta %s', $shares > 0 ? 'Buy' : 'Sell', abs($shares), $text), [new OrderLeg(Contract::stock(), $shares)], $this->market);
            }
        }

        return $suggestions;
    }

    // Trades

    private function trade(Trade $trade): Advice
    {
        if ([] === $trade->options) {
            $findings = $this->shares($trade);
        } elseif ($trade->isCredit()) {
            $findings = $this->credit($trade);
        } else {
            $findings = $this->debit($trade);
        }

        $metrics = [];
        if ([] !== $trade->options) {
            $metrics['P&L'] = \sprintf('%s (%s of the %s)', self::money($trade->pnl(), true), self::pct($trade->profitPct() ?? 0.0, true), $trade->profitBase());
            $metrics['DTE'] = (string) $trade->dte;
            $shorts = $trade->shorts();
            if ([] !== $shorts) {
                $metrics['Short deltas'] = implode(', ', array_map(static fn (PositionView $view): string => number_format(abs($view->quote->greeks->delta), 2), $shorts));
            }
            $metrics['Max loss'] = null === $trade->maxLoss ? ($trade->undefinedRisk ? 'Undefined' : '–') : self::money($trade->maxLoss);
        } else {
            $metrics['P&L'] = self::money($trade->shares->unrealizedPnl, true);
        }

        return $this->advice($this->title($trade), $findings, $metrics, $trade->keys());
    }

    /**
     * @return list<array{Flag, string, list<Suggestion>}>
     */
    private function credit(Trade $trade): array
    {
        $findings = [];
        $dte = $trade->dte;
        $profit = $trade->profitPct() ?? 0.0;
        $itm = array_values(array_filter($trade->shorts(), static fn (PositionView $view): bool => $view->quote->intrinsic > 0));
        $tested = $this->tested($trade);
        $profitTarget = $trade->timeSpread || \in_array($trade->label, self::PINNED, true) ? self::SHORT_PROFIT_TARGET : self::PROFIT_TARGET;

        if ([] !== $itm && $dte <= self::EXPIRY_DTE) {
            $puts = [] === array_filter($itm, static fn (PositionView $view): bool => OptionRight::Call === $view->position->contract->right);
            $calls = [] === array_filter($itm, static fn (PositionView $view): bool => OptionRight::Put === $view->position->contract->right);
            $strike = Contract::formatStrike($itm[0]->position->contract->strike);
            if (TradingGoal::Acquire === $this->game->goal && $puts) {
                $longs = array_filter($trade->longs(OptionRight::Put), static fn (PositionView $view): bool => $view->quote->intrinsic > 0);
                $findings[] = [Flag::Yellow, \sprintf('Assignment is likely: you would buy %d shares at $%s, as planned.', ($this->contracts($itm) - $this->contracts($longs)) * Contract::MULTIPLIER, $strike), array_filter([
                    $this->roll(Stance::Aggressive, $trade, [] === $trade->longs() ? $itm : $trade->options, 1, 0, 'Keep collecting premium: roll out to %s, same strike'),
                    new Suggestion(Stance::Neutral, 'Let it be assigned and own the shares'),
                    $this->close(Stance::Defensive, $trade),
                ])];
            } elseif ($calls && null !== $trade->shares) {
                $findings[] = [Flag::Yellow, \sprintf('The shares will likely be called away at $%s.', $strike), array_filter([
                    $this->roll(Stance::Aggressive, $trade, $itm, $this->shiftTo($trade->expiry, $this->entryExpiry), 2, 'Keep the shares: roll up two strikes and out to %s'),
                    $this->roll(Stance::Neutral, $trade, $itm, $this->shiftTo($trade->expiry, $this->entryExpiry), 0, 'Roll out to %s, same strike'),
                    new Suggestion(Stance::Defensive, 'Let the shares go at the strike'),
                ])];
            } else {
                $findings[] = [Flag::Red, \sprintf('%s is in the money with %d days left: assignment and pin risk.', $this->legName($itm[0]), $dte), array_filter([
                    $this->roll(Stance::Aggressive, $trade, $trade->options, 1, 0, 'Roll out to %s, same strikes'),
                    $this->roll(Stance::Neutral, $trade, $trade->options, $this->shiftTo($trade->expiry, $this->entryExpiry), 0, 'Roll out to %s (about 45 DTE), same strikes'),
                    $this->close(Stance::Defensive, $trade),
                ])];
            }
        } elseif ([] !== $tested && $dte <= self::MANAGE_DTE) {
            $findings[] = [Flag::Red, \sprintf('%s is tested (%.2fΔ) inside 21 days: gamma risk grows quickly.', $this->legName($tested[0]), abs($tested[0]->quote->greeks->delta)), array_filter([
                $this->rollAndRecenter($trade, $tested),
                $this->roll(Stance::Neutral, $trade, $trade->options, $this->shiftTo($trade->expiry, $this->entryExpiry), 0, 'Roll out to %s (about 45 DTE), same strikes'),
                $this->close(Stance::Defensive, $trade),
            ])];
        }

        $lossBase = max($trade->openCash, $trade->maxGain());
        if ($trade->undefinedRisk && $trade->pnl() <= -self::LOSS_MULTIPLE * $lossBase) {
            $findings[] = [Flag::Red, \sprintf('The loss is %s the %s.', self::multiple(-$trade->pnl() / $lossBase), $lossBase > $trade->openCash + 0.005 ? 'max profit' : 'credit received'), array_filter([
                $this->roll(Stance::Aggressive, $trade, $trade->options, $this->shiftTo($trade->expiry, $this->entryExpiry), 0, 'Roll out to %s (about 45 DTE) for more time'),
                ...([] !== $tested && $dte > self::MANAGE_DTE ? $this->adjustUntested($trade, $tested) : []),
                [] === $tested ? null : $this->close(Stance::Neutral, $trade, $tested[0]->position->contract->right, 'Close the tested side'),
                $this->close(Stance::Defensive, $trade),
            ])];
        }

        if ('Inverted strangle' === $trade->label && null !== $trade->maxProfit && $trade->maxProfit <= 0) {
            $findings[] = [Flag::Red, \sprintf('The credit does not cover the inversion width: expiry locks in a loss of %s.', self::money(-$trade->maxProfit)), array_filter([
                $this->roll(Stance::Neutral, $trade, $trade->options, $this->shiftTo($trade->expiry, $this->entryExpiry), 0, 'Roll out to %s for a credit, same strikes'),
                $this->close(Stance::Defensive, $trade),
            ])];
        }

        if ([] !== $tested && $dte > self::MANAGE_DTE) {
            $findings[] = [Flag::Yellow, \sprintf('%s is tested (%.2fΔ).', $this->legName($tested[0]), abs($tested[0]->quote->greeks->delta)), array_filter([
                ...(null === $this->untested($trade, $tested) ? [new Suggestion(Stance::Aggressive, 'Hold: time is still on your side')] : $this->adjustUntested($trade, $tested)),
                $this->roll(Stance::Neutral, $trade, $trade->options, $this->shiftTo($trade->expiry, $this->entryExpiry), 0, 'Roll out to %s for a credit, same strikes'),
                $this->close(Stance::Defensive, $trade, $tested[0]->position->contract->right, 'Close the tested side'),
            ])];
        }

        if (!$trade->undefinedRisk && null !== $trade->maxLoss && $trade->maxLoss > 0 && -$trade->pnl() >= 0.5 * $trade->maxLoss) {
            $findings[] = [Flag::Yellow, \sprintf('The loss is %s of the max loss.', self::pct(-$trade->pnl() / $trade->maxLoss)), array_filter([
                new Suggestion(Stance::Aggressive, 'Hold to expiry: the risk is defined'),
                $this->roll(Stance::Neutral, $trade, $trade->options, $this->shiftTo($trade->expiry, $this->entryExpiry), 0, 'Roll out to %s for a credit, same strikes'),
                $this->close(Stance::Defensive, $trade),
            ])];
        }

        $earnings = $this->game->market->nextEarnings;
        if ($trade->undefinedRisk && null !== $earnings && $earnings->date <= $trade->expiry) {
            $findings[] = [Flag::Yellow, \sprintf('Earnings on %s, before expiry: expect a gap.', $earnings->date->format('M j')), array_filter([
                new Suggestion(Stance::Aggressive, 'Hold: implied vol falls after the report'),
                $this->order(Stance::Neutral, 'Buy wings 5% out to define the risk', $this->wings($trade)),
                $this->close(Stance::Defensive, $trade),
            ])];
        }

        if ([] === $tested && $dte <= self::MANAGE_DTE && $profit < $profitTarget) {
            $findings[] = [Flag::Yellow, \sprintf('%d days left: gamma now grows faster than theta.', $dte), array_filter([
                new Suggestion(Stance::Aggressive, 'Hold to expiry'),
                $this->roll(Stance::Neutral, $trade, $trade->options, $this->shiftTo($trade->expiry, $this->entryExpiry), 0, 'Roll out to %s (about 45 DTE), same strikes'),
                $this->close(Stance::Defensive, $trade),
            ])];
        }

        if ($profit >= $profitTarget) {
            $findings[] = [Flag::Yellow, \sprintf('%s of the max profit is in: take it and free the buying power.', self::pct($profit)), array_filter([
                $this->order(Stance::Aggressive, \sprintf('Close and reopen at %s, %s', $this->entryExpiry->format('M j'), $this->shortDeltas($trade)), $this->reopen($trade)),
                $this->close(Stance::Neutral, $trade),
            ])];
        }

        if ([] === $findings) {
            $deltas = array_map(static fn (PositionView $view): string => number_format(abs($view->quote->greeks->delta), 2).'Δ', $trade->shorts());
            $findings[] = [Flag::Green, \sprintf('%s of the max profit so far, %d DTE, %s at %s.', self::pct($profit, true), $dte, \count($deltas) > 1 ? 'shorts' : 'short', self::join($deltas)), []];
        }

        return $findings;
    }

    /**
     * @return list<array{Flag, string, list<Suggestion>}>
     */
    private function debit(Trade $trade): array
    {
        $findings = $this->uncoveredShorts($trade);
        $profit = $trade->profitPct() ?? 0.0;
        $target = $trade->timeSpread ? self::SHORT_PROFIT_TARGET : self::PROFIT_TARGET;

        if ($trade->timeSpread && $trade->dte <= self::EXPIRY_DTE && [] !== $trade->shorts()) {
            $findings[] = [Flag::Red, \sprintf('The short front leg expires in %d days.', $trade->dte), array_filter([
                $this->roll(Stance::Aggressive, $trade, $trade->shorts(), 1, 0, 'Roll the front leg out to %s'),
                $this->close(Stance::Defensive, $trade),
            ])];
        }
        if ($profit >= $target) {
            $findings[] = [Flag::Yellow, \sprintf('The trade made %s of the %s: consider taking it.', self::pct($profit), $trade->profitBase()), array_filter([
                new Suggestion(Stance::Aggressive, 'Let it run'),
                $this->close(Stance::Neutral, $trade),
            ])];
        } elseif ($trade->risksMoreThanTheDebit() && $profit <= -0.5) {
            $findings[] = [Flag::Yellow, \sprintf('The loss is %s of the max loss.', self::pct(-$profit)), array_filter([
                new Suggestion(Stance::Aggressive, 'Hold to expiry: the risk is defined'),
                $this->close(Stance::Defensive, $trade),
            ])];
        } elseif ($trade->dte <= self::MANAGE_DTE && $profit <= -0.5) {
            $findings[] = [Flag::Yellow, \sprintf('Half the debit is lost with %d days left, and time decay speeds up.', $trade->dte), array_filter([
                new Suggestion(Stance::Aggressive, 'Hold for a move'),
                $this->close(Stance::Neutral, $trade),
            ])];
        }
        if ([] === $findings) {
            $findings[] = [Flag::Green, \sprintf('%s of the %s so far, %d DTE.', self::pct($profit, true), $trade->profitBase(), $trade->dte), []];
        }

        return $findings;
    }

    /**
     * Tested short options that nothing covers, in a trade opened for a debit. They can lose far more than the debit.
     *
     * @return list<array{Flag, string, list<Suggestion>}>
     */
    private function uncoveredShorts(Trade $trade): array
    {
        $uncovered = static fn (PositionView $view): bool => \in_array($view->position->contract->right, $trade->uncovered, true);
        $tested = array_values(array_filter($this->tested($trade), $uncovered));
        if ([] === $tested) {
            return [];
        }

        $expiry = $tested[0]->position->contract->expiry;
        $days = TradingCalendar::calendarDays($this->market->state->date, $expiry);
        $delta = abs($tested[0]->quote->greeks->delta);
        $premium = array_sum(array_map(static fn (PositionView $view): float => -$view->position->quantity * $view->position->averagePrice * Contract::MULTIPLIER, array_filter($trade->shorts(), $uncovered)));
        $suggestions = array_filter([
            $this->roll(Stance::Aggressive, $trade, $tested, $this->shiftTo($expiry, $this->entryExpiry), 0, 'Roll the tested side out to %s, same strike'),
            $this->order(Stance::Neutral, 'Buy wings 5% out to define the risk', $this->wings($trade)),
            $this->close(Stance::Defensive, $trade),
        ]);

        $findings = [];
        if ($days <= self::EXPIRY_DTE && $tested[0]->quote->intrinsic > 0) {
            $findings[] = [Flag::Red, \sprintf('%s is in the money with %d days left: assignment and pin risk.', $this->legName($tested[0]), $days), $suggestions];
        } elseif ($days <= self::MANAGE_DTE) {
            $findings[] = [Flag::Red, \sprintf('%s is tested (%.2fΔ) inside 21 days: gamma risk grows quickly.', $this->legName($tested[0]), $delta), $suggestions];
        }
        if ($premium > 0.005 && $trade->pnl() <= -self::LOSS_MULTIPLE * $premium) {
            $findings[] = [Flag::Red, \sprintf('The loss is %s the premium of the short options.', self::multiple(-$trade->pnl() / $premium)), $suggestions];
        }
        if ($days > self::MANAGE_DTE) {
            $findings[] = [Flag::Yellow, \sprintf('%s is tested (%.2fΔ).', $this->legName($tested[0]), $delta), $suggestions];
        }

        return $findings;
    }

    /**
     * @return list<array{Flag, string, list<Suggestion>}>
     */
    private function shares(Trade $trade): array
    {
        $position = $trade->shares->position;
        $long = $position->quantity > 0;
        $lots = intdiv(abs($position->quantity), Contract::MULTIPLIER);
        $right = $long ? OptionRight::Call : OptionRight::Put;
        $what = $long ? 'covered call' : 'covered put';
        if (0 === $lots) {
            return [[Flag::Green, \sprintf('Fewer than 100 shares: too few for a %s.', $what), []]];
        }

        if ($long && TradingGoal::Acquire === $this->game->goal) {
            return [[Flag::Green, \sprintf('You hold %d shares, as planned.', $position->quantity), array_filter([
                $this->coveredStrangle($position, $lots),
                $this->order(Stance::Neutral, 'Optional: sell a 0.16Δ call above your cost basis, to earn while you hold', $this->coveringLegs($position, $lots, 0.16)),
            ])]];
        }

        $protection = $long ? OptionRight::Put : OptionRight::Call;
        $collar = $this->coveringLegs($position, $lots, $this->target);
        if (null !== $collar) {
            $collar[] = new OrderLeg(Contract::option($protection, StrikeFinder::byDelta($this->market, $protection, $this->entryExpiry, 0.20), $this->entryExpiry), $lots);
        }

        return [[Flag::Yellow, \sprintf('%d shares without a %s: sell one %s your cost basis of $%s.', abs($position->quantity), $long ? 'call' : 'put', $long ? 'above' : 'below', number_format($position->averagePrice, 2)), array_filter([
            $this->order(Stance::Aggressive, \sprintf('Sell %d %s at %.2fΔ: more premium, more likely to be assigned', $lots, $long ? 'calls' : 'puts', min($this->target + 0.10, 0.50)), $this->coveringLegs($position, $lots, min($this->target + 0.10, 0.50))),
            $this->order(Stance::Neutral, \sprintf('Sell %d %s at %.2fΔ', $lots, $long ? 'calls' : 'puts', $this->target), $this->coveringLegs($position, $lots, $this->target)),
            $this->order(Stance::Defensive, \sprintf('Collar: sell the %.2fΔ %s and buy a 0.20Δ %s', $this->target, $long ? 'call' : 'put', $long ? 'put' : 'call'), $collar),
        ])]];
    }

    // New trades

    /**
     * @param list<PositionView> $views
     */
    private function ideas(array $views): ?Advice
    {
        $ivRank = $this->game->history->ivRank();
        $limit = self::usageLimit($ivRank);
        $usage = $this->usage();
        if (!$this->game->isActive() || $usage > $limit - 0.10) {
            return null;
        }

        [$low, $high] = $this->band();
        $deltaPct = $this->deltaPct($views);
        $goal = $this->game->goal;
        $delta = $this->target;
        $side = match (true) {
            TradingGoal::Acquire === $goal => OptionRight::Put,
            $deltaPct > $high => OptionRight::Call,
            $deltaPct < $low => OptionRight::Put,
            Direction::Bullish === $this->game->direction => OptionRight::Put,
            Direction::Bearish === $this->game->direction => OptionRight::Call,
            default => null,
        };

        $expiry = $this->entryExpiry;
        $rich = $ivRank >= self::IDEA_IV_RANK;
        $suggestions = [];
        if (null === $side) {
            if ($rich) {
                $suggestions[] = $this->idea(Stance::Aggressive, \sprintf('Short strangle at %.2fΔ', $delta), [$this->short(OptionRight::Put, $delta), $this->short(OptionRight::Call, $delta)], false);
                $suggestions[] = $this->idea(Stance::Neutral, \sprintf('Iron condor, shorts at %.2fΔ, wings 10%% out', $delta), $this->condor($delta, self::WIDE_WING), true);
            }
            $suggestions[] = $this->idea(Stance::Defensive, \sprintf('Iron condor, shorts at %.2fΔ, wings 5%% out, half size', $delta), $this->condor($delta, self::WING), true, 0.5);
            if ($ivRank >= self::HIGH_IV_RANK) {
                $straddle = $this->straddle();
                $strike = $straddle[0]->contract->strike;
                $credit = Suggestion::price($straddle, $this->market) / Contract::MULTIPLIER;
                // Wings near the breakevens: about the credit away from the strike.
                $low = StrikeFinder::nearest($this->market, $expiry, $strike - $credit);
                $high = StrikeFinder::nearest($this->market, $expiry, $strike + $credit);
                $suggestions[] = $this->idea(Stance::Aggressive, \sprintf('Short straddle at $%s', Contract::formatStrike($strike)), $straddle, false);
                $suggestions[] = $this->idea(Stance::Neutral, \sprintf('Iron butterfly at $%s, wings at $%s and $%s, about the credit away', Contract::formatStrike($strike), Contract::formatStrike($low), Contract::formatStrike($high)), [
                    new OrderLeg(Contract::option(OptionRight::Put, $low, $expiry), 1),
                    ...$straddle,
                    new OrderLeg(Contract::option(OptionRight::Call, $high, $expiry), 1),
                ], true);
            }
        } elseif (TradingGoal::Acquire === $goal) {
            // The shares are the point: every idea keeps a cash-secured put, and only a buyer who is not bullish sells a call above it.
            $put = $this->short(OptionRight::Put, $delta);
            $bullish = Direction::Bullish === $this->game->direction;
            if ($rich) {
                $suggestions[] = $bullish
                    ? $this->idea(Stance::Aggressive, \sprintf('Short put at %.2fΔ', min($delta + 0.10, 0.50)), [$this->short(OptionRight::Put, min($delta + 0.10, 0.50))], false)
                    : $this->idea(Stance::Aggressive, \sprintf('Strangle: cash-secured put at %.2fΔ, call at %.2fΔ', $delta, self::ACQUIRE_CALL_DELTA), [$put, $this->short(OptionRight::Call, self::ACQUIRE_CALL_DELTA)], false, cashSecured: true);
                $suggestions[] = $this->idea(Stance::Neutral, \sprintf('Cash-secured put at %.2fΔ', $delta), [$put], false, cashSecured: true);
            }
            $lizard = $bullish ? null : $this->lizard($put, OptionRight::Call, self::ACQUIRE_CALL_DELTA);
            $suggestions[] = null === $lizard
                ? $this->idea(Stance::Defensive, \sprintf('Cash-secured put at %.2fΔ, half size', $delta), [$put], false, 0.5, cashSecured: true)
                : $this->idea(Stance::Defensive, \sprintf('Jade lizard: cash-secured put at %.2fΔ, call spread above for no upside risk', $delta), $lizard, false, cashSecured: true);
            $ratio = $rich && !$bullish ? $this->ratio($delta) : null;
            if (null !== $ratio) {
                $suggestions[] = $this->idea(Stance::Neutral, \sprintf('Put ratio spread: buy 1 put at %.2fΔ, sell 2 at $%s, for a credit', $delta, Contract::formatStrike($ratio[0]->contract->strike)), $ratio, false, cashSecured: true);
            }
        } else {
            $name = OptionRight::Put === $side ? 'put' : 'call';
            if ($rich) {
                $aggressive = min($delta + 0.10, 0.50);
                $suggestions[] = $this->idea(Stance::Aggressive, \sprintf('Short %s at %.2fΔ', $name, $aggressive), [$this->short($side, $aggressive)], false);
                $suggestions[] = $this->idea(Stance::Neutral, \sprintf('Short %s at %.2fΔ', $name, $delta), [$this->short($side, $delta)], false);
            }
            $short = $this->short($side, $delta);
            $wing = new OrderLeg(Contract::option($side, StrikeFinder::nearest($this->market, $expiry, $short->contract->strike + (OptionRight::Put === $side ? -1 : 1) * self::WING * $this->market->spot()), $expiry), 1);
            $suggestions[] = $this->idea(Stance::Defensive, \sprintf('%s credit spread, short at %.2fΔ, wing 5%% out', ucfirst($name), $delta), [$short, $wing], true);
            $fly = $rich ? $this->brokenWing($side, $delta) : null;
            if (null !== $fly) {
                $suggestions[] = $this->idea(Stance::Defensive, \sprintf('%s broken wing butterfly: buy $%s, sell 2 at $%s, buy $%s, for a credit', ucfirst($name), ...array_map(static fn (OrderLeg $leg): string => Contract::formatStrike($leg->contract->strike), $fly)), $fly, true);
            }
            if (!$rich) {
                // Buy the other right: a bullish plan sells puts and buys a call spread.
                $spread = $this->debitSpread(OptionRight::Put === $side ? OptionRight::Call : OptionRight::Put);
                $suggestions[] = $this->idea(Stance::Aggressive, \sprintf('%s debit spread $%s/$%s: buy the 0.50Δ, sell one 5%% out', OptionRight::Put === $side ? 'Call' : 'Put', Contract::formatStrike($spread[0]->contract->strike), Contract::formatStrike($spread[1]->contract->strike)), $spread, true);
            }
            if ($rich && OptionRight::Call === $side && Direction::Bearish === $this->game->direction) {
                // The naked call must earn more than the put spread can lose, so it moves nearer the money until it does.
                foreach (range($delta, 0.50, 0.05) as $callDelta) {
                    $lizard = $this->lizard($this->short(OptionRight::Call, $callDelta), OptionRight::Put, $delta);
                    if (null !== $lizard) {
                        $suggestions[] = $this->idea(Stance::Aggressive, \sprintf('Reverse jade lizard: short call at %.2fΔ, put spread from %.2fΔ, no downside risk', $callDelta, $delta), $lizard, false);
                        break;
                    }
                }
            }
        }

        $reasons = [match (true) {
            $rich => \sprintf('Buying power is free (%s used) and IV rank is %d: premium is rich.', self::pct($usage), round($ivRank * 100)),
            TradingGoal::Acquire === $goal => \sprintf('IV rank is %d: premium is cheap, and waiting is fine. A cash-secured put still buys the stock below today\'s price.', round($ivRank * 100)),
            default => \sprintf('IV rank is %d: premium is cheap. A calendar spread is long vega: it gains if IV rises while the stock stays near its strike, and it risks only the debit.%s Waiting is fine too; if you trade, keep the risk defined.', round($ivRank * 100), null === $side ? '' : ' A debit spread follows your direction for a known cost.'),
        }];
        if (!$rich && TradingGoal::Acquire !== $goal) {
            [$calendar, $blocked] = $this->calendar($side);
            array_unshift($suggestions, $calendar);
            if (null !== $blocked) {
                $reasons[] = $blocked;
            }
        }

        $suggestions = array_values(array_filter($suggestions));
        if ([] === $suggestions) {
            return null;
        }

        return new Advice($rich ? Flag::Yellow : Flag::Green, \sprintf('New trade ideas, %s (%d DTE)', $expiry->format('M j'), TradingCalendar::calendarDays($this->market->state->date, $expiry)), $reasons, [], $suggestions);
    }

    /**
     * A calendar spread for cheap premium: at the money for a neutral plan, out of the money on the side the plan
     * leans to. Returns the suggestion, or the reason there is none.
     *
     * @param OptionRight|null $side the right the coach would sell: puts lean bullish, calls bearish
     *
     * @return array{?Suggestion, ?string}
     */
    private function calendar(?OptionRight $side): array
    {
        $front = $this->entryExpiry;
        $back = StrategyBuilder::defaultBackExpiry($this->market, $front);
        if ($back <= $front) {
            return [null, null];
        }
        // The vol surface adds the event's variance only to expiries after it: the back month would lose it after the report.
        $earnings = $this->game->market->nextEarnings;
        if (null !== $earnings && $earnings->date > $front && $earnings->date <= $back) {
            return [null, \sprintf('No calendar: earnings on %s fall between its expiries, and the back month loses its earnings premium after the report.', $earnings->date->format('M j'))];
        }

        [$right, $strike] = match ($side) {
            null => [OptionRight::Call, StrikeFinder::nearest($this->market, $front, $this->market->spot())],
            OptionRight::Put => [OptionRight::Call, StrikeFinder::byDelta($this->market, OptionRight::Call, $front, self::CALENDAR_LEAN_DELTA)],
            OptionRight::Call => [OptionRight::Put, StrikeFinder::byDelta($this->market, OptionRight::Put, $front, self::CALENDAR_LEAN_DELTA)],
        };
        $short = Contract::option($right, $strike, $front);
        $long = Contract::option($right, StrikeFinder::nearest($this->market, $back, $strike), $back);
        $text = \sprintf(
            '%s calendar at %s, sell %s at %d%% IV, buy %s at %d%% IV',
            OptionRight::Call === $right ? 'Call' : 'Put',
            Contract::formatStrike($strike),
            $front->format('M j'),
            round($this->market->iv($short) * 100),
            $back->format('M j'),
            round($this->market->iv($long) * 100),
        );

        return [$this->idea(Stance::Neutral, $text, [new OrderLeg($short, -1), new OrderLeg($long, 1)], true), null];
    }

    /**
     * Sizes one unit of a new trade and returns it as a suggestion, or null when not even one unit fits.
     *
     * @param list<OrderLeg> $unit
     */
    private function idea(Stance $stance, string $text, array $unit, bool $defined, float $fraction = 1.0, bool $cashSecured = false): ?Suggestion
    {
        $unitMargin = MarginCalculator::requirement(array_map(static fn (OrderLeg $leg): Position => new Position($leg->contract, $leg->quantity, 0.0, 0), $unit), $this->market);
        if ($unitMargin <= 0) {
            return null;
        }
        if ($defined) {
            $unitLoss = TradeGrouper::maxLoss(array_map(static fn (OrderLeg $leg): array => [$leg->contract, $leg->quantity], $unit), Suggestion::price($unit, $this->market));
            $quantity = $unitLoss > 0 ? (int) floor(self::DEFINED_SIZE * $this->netLiq / $unitLoss) : 1;
        } else {
            $quantity = (int) floor(self::UNDEFINED_SIZE * $this->netLiq / $unitMargin);
        }
        $quantity = max(1, (int) floor(max(1, $quantity) * $fraction));
        $quantity = min($quantity, (int) floor(($this->netLiq - $this->margin) / $unitMargin));
        if ($cashSecured) {
            $quantity = min($quantity, (int) floor($this->game->portfolio->cash / ($unit[0]->contract->strike * Contract::MULTIPLIER)));
        }
        if ($quantity < 1) {
            return null;
        }

        $legs = array_map(static fn (OrderLeg $leg): OrderLeg => new OrderLeg($leg->contract, $leg->quantity * $quantity), $unit);

        return Suggestion::order($stance, \sprintf('%d × %s', $quantity, lcfirst($text)), $legs, $this->market);
    }

    /**
     * A naked short with a credit spread of the other right, its long leg as far out as the credit still covers the width.
     * So a jade lizard (naked put) cannot lose in a rally, and a reverse one (naked call) cannot lose in a crash.
     *
     * @return list<OrderLeg>|null null when the credit does not cover even the nearest width
     */
    private function lizard(OrderLeg $naked, OptionRight $right, float $delta): ?array
    {
        $short = $this->short($right, $delta);
        $call = OptionRight::Call === $right;
        $beyond = array_values(array_filter($this->market->strikes($this->entryExpiry), static fn (float $strike): bool => $call ? $strike > $short->contract->strike : $strike < $short->contract->strike));
        $covered = null;
        foreach ($call ? $beyond : array_reverse($beyond) as $strike) {
            $legs = [$naked, $short, new OrderLeg(Contract::option($right, $strike, $this->entryExpiry), 1)];
            if (Suggestion::price($legs, $this->market) < abs($strike - $short->contract->strike) * Contract::MULTIPLIER) {
                break;
            }
            $covered = $legs;
        }

        return $covered;
    }

    /**
     * Buys one put at the delta and sells two below it, as far below as the order still opens for a credit.
     * A rally then loses nothing, and in a crash the extra short put buys the shares.
     *
     * @return list<OrderLeg>|null the short leg first, null when even the next strike down is a debit
     */
    private function ratio(float $delta): ?array
    {
        $long = new OrderLeg(Contract::option(OptionRight::Put, StrikeFinder::byDelta($this->market, OptionRight::Put, $this->entryExpiry, $delta), $this->entryExpiry), 1);
        $below = array_filter($this->market->strikes($this->entryExpiry), static fn (float $strike): bool => $strike < $long->contract->strike);
        $ratio = null;
        foreach (array_reverse($below) as $strike) {
            $legs = [new OrderLeg(Contract::option(OptionRight::Put, $strike, $this->entryExpiry), -2), $long];
            if (Suggestion::price($legs, $this->market) <= 0) {
                break;
            }
            $ratio = $legs;
        }

        return $ratio;
    }

    /**
     * @return list<OrderLeg> the at-the-money short put and short call
     */
    private function straddle(): array
    {
        $strike = StrikeFinder::nearest($this->market, $this->entryExpiry, $this->market->spot());

        return [
            new OrderLeg(Contract::option(OptionRight::Put, $strike, $this->entryExpiry), -1),
            new OrderLeg(Contract::option(OptionRight::Call, $strike, $this->entryExpiry), -1),
        ];
    }

    /**
     * Sells two options at the delta, buys one a strike nearer the money, and buys one on the far side, past at least
     * one skipped strike, at the first strike where the order opens for a credit. The near side then has no risk, and
     * the far side has the smallest risk that still gives a credit.
     *
     * @return list<OrderLeg>|null near, short and far legs, or null without a credit within 5 strikes
     */
    private function brokenWing(OptionRight $right, float $delta): ?array
    {
        $strikes = $this->market->strikes($this->entryExpiry);
        $short = StrikeFinder::byDelta($this->market, $right, $this->entryExpiry, $delta);
        $i = array_search($short, $strikes, true);
        $towardsMoney = OptionRight::Put === $right ? 1 : -1;
        $leg = fn (float $strike, int $quantity): OrderLeg => new OrderLeg(Contract::option($right, $strike, $this->entryExpiry), $quantity);
        if (false === $i || !isset($strikes[$i + $towardsMoney])) {
            return null;
        }
        for ($skip = 2; $skip <= 5 && isset($strikes[$i - $towardsMoney * $skip]); ++$skip) {
            $legs = [$leg($strikes[$i + $towardsMoney], 1), $leg($short, -2), $leg($strikes[$i - $towardsMoney * $skip], 1)];
            if (Suggestion::price($legs, $this->market) > 0) {
                return $legs;
            }
        }

        return null;
    }

    /**
     * @return array{OrderLeg, OrderLeg} a long option at 0.50Δ and a short one 5% further out
     */
    private function debitSpread(OptionRight $right): array
    {
        $long = StrikeFinder::byDelta($this->market, $right, $this->entryExpiry, 0.50);
        $short = StrikeFinder::nearest($this->market, $this->entryExpiry, $long + (OptionRight::Call === $right ? 1 : -1) * self::WING * $this->market->spot());

        return [
            new OrderLeg(Contract::option($right, $long, $this->entryExpiry), 1),
            new OrderLeg(Contract::option($right, $short, $this->entryExpiry), -1),
        ];
    }

    /**
     * Shares of the stock the player wants, plus a covered call and a put below to buy more. The puts are cash-secured.
     */
    private function coveredStrangle(Position $shares, int $lots): ?Suggestion
    {
        $strike = StrikeFinder::byDelta($this->market, OptionRight::Put, $this->entryExpiry, $this->target);
        $puts = min($lots, (int) floor($this->game->portfolio->cash / ($strike * Contract::MULTIPLIER)));
        $calls = $this->coveringLegs($shares, $lots, self::ACQUIRE_CALL_DELTA);
        if ($puts < 1 || null === $calls) {
            return null;
        }

        return $this->order(Stance::Aggressive, \sprintf('Covered strangle: sell %d calls at %.2fΔ above your cost basis and %d puts at %.2fΔ, to buy more shares lower', $lots, self::ACQUIRE_CALL_DELTA, $puts, $this->target), [
            ...$calls,
            new OrderLeg(Contract::option(OptionRight::Put, $strike, $this->entryExpiry), -$puts),
        ]);
    }

    private function short(OptionRight $right, float $delta): OrderLeg
    {
        return new OrderLeg(Contract::option($right, StrikeFinder::byDelta($this->market, $right, $this->entryExpiry, $delta), $this->entryExpiry), -1);
    }

    /**
     * @return list<OrderLeg>
     */
    private function condor(float $delta, float $wing): array
    {
        $put = $this->short(OptionRight::Put, $delta);
        $call = $this->short(OptionRight::Call, $delta);
        $width = $wing * $this->market->spot();

        return [
            new OrderLeg(Contract::option(OptionRight::Put, StrikeFinder::nearest($this->market, $this->entryExpiry, $put->contract->strike - $width), $this->entryExpiry), 1),
            $put,
            $call,
            new OrderLeg(Contract::option(OptionRight::Call, StrikeFinder::nearest($this->market, $this->entryExpiry, $call->contract->strike + $width), $this->entryExpiry), 1),
        ];
    }

    // Orders

    private function close(Stance $stance, Trade $trade, ?OptionRight $right = null, ?string $text = null): Suggestion
    {
        $legs = $this->closeLegs($trade, $right);
        $what = null === $trade->shares || [] === $trade->options ? 'Close' : (OptionRight::Put === ($right ?? $trade->options[0]->position->contract->right) ? 'Buy back the put' : 'Buy back the call');

        return Suggestion::order($stance, $text ?? $what, $legs, $this->market);
    }

    /**
     * @return list<OrderLeg>
     */
    private function closeLegs(Trade $trade, ?OptionRight $right = null): array
    {
        $views = [] === $trade->options ? [$trade->shares] : $trade->options;
        $legs = [];
        foreach ($views as $view) {
            if (null === $right || $view->position->contract->right === $right) {
                $legs[] = new OrderLeg($view->position->contract, -$view->position->quantity);
            }
        }

        return $legs;
    }

    /**
     * Rolls positions $shift listed expiries out and $strikes strike steps (up for calls, down for puts), only for a credit.
     * $text holds a %s for the new expiry.
     *
     * @param list<PositionView> $views
     */
    private function roll(Stance $stance, Trade $trade, array $views, int $shift, int $strikes, string $text): ?Suggestion
    {
        $legs = [];
        foreach ($views as $view) {
            $contract = $view->position->contract;
            $step = OptionRight::Call === $contract->right ? $strikes : -$strikes;
            $legs = array_merge($legs, StrategyBuilder::roll($this->game->portfolio, $this->market, [$contract->key()], max(1, $shift), $step));
        }
        if ([] === $legs || Suggestion::price($legs, $this->market) <= 0) {
            return null;
        }

        return Suggestion::order($stance, \sprintf($text, $legs[1]->contract->expiry->format('M j')), $legs, $this->market);
    }

    /**
     * The delta to sell a short of this right at. An acquirer sells the call only for extra income above the put, so the
     * call keeps the delta of the strangle and jade lizard ideas.
     */
    private function targetFor(OptionRight $right): float
    {
        return TradingGoal::Acquire === $this->game->goal && OptionRight::Call === $right ? self::ACQUIRE_CALL_DELTA : $this->target;
    }

    private function shortDeltas(Trade $trade): string
    {
        $rights = array_unique(array_map(static fn (PositionView $view): string => $view->position->contract->right->value, $trade->shorts()));
        if (2 === \count($rights) && $this->targetFor(OptionRight::Put) !== $this->targetFor(OptionRight::Call)) {
            return \sprintf('the put at %.2fΔ and the call at %.2fΔ', $this->targetFor(OptionRight::Put), $this->targetFor(OptionRight::Call));
        }

        return \sprintf('shorts at %.2fΔ', [] === $rights ? $this->target : $this->targetFor(OptionRight::from(reset($rights))));
    }

    /**
     * Rolls a two-sided trade out to about 45 DTE: the tested side keeps its strike, the untested side moves to the target delta.
     *
     * @param list<PositionView> $tested
     */
    private function rollAndRecenter(Trade $trade, array $tested): ?Suggestion
    {
        $untested = $this->untested($trade, $tested);
        if (null === $untested || $this->entryExpiry <= $trade->expiry) {
            return null;
        }
        $legs = $this->closeLegs($trade);
        foreach ($tested as $view) {
            $legs[] = new OrderLeg(Contract::option($view->position->contract->right, StrikeFinder::nearest($this->market, $this->entryExpiry, $view->position->contract->strike), $this->entryExpiry), $view->position->quantity);
        }
        $target = $this->targetFor($untested[0]->position->contract->right);
        foreach ($untested as $view) {
            $right = $view->position->contract->right;
            $legs[] = new OrderLeg(Contract::option($right, StrikeFinder::byDelta($this->market, $right, $this->entryExpiry, $target), $this->entryExpiry), $view->position->quantity);
        }
        if (Suggestion::price($legs, $this->market) <= 0) {
            return null;
        }

        return Suggestion::order(Stance::Aggressive, \sprintf('Roll out to %s, and move the untested side to %.2fΔ', $this->entryExpiry->format('M j'), $target), $legs, $this->market);
    }

    /**
     * Closes and reopens the same structure at the entry expiry, shorts at the target delta and wings at the same distance.
     *
     * @return list<OrderLeg>|null
     */
    private function reopen(Trade $trade): ?array
    {
        if ($trade->timeSpread || $this->entryExpiry <= $this->market->state->date) {
            return null;
        }
        $legs = $this->closeLegs($trade);
        $shortStrikes = [];
        foreach ($trade->shorts() as $view) {
            $right = $view->position->contract->right;
            $shortStrikes[$right->value] ??= [$view->position->contract->strike, StrikeFinder::byDelta($this->market, $right, $this->entryExpiry, $this->targetFor($right))];
            $legs[] = new OrderLeg(Contract::option($right, $shortStrikes[$right->value][1], $this->entryExpiry), $view->position->quantity);
        }
        foreach ($trade->longs() as $view) {
            $contract = $view->position->contract;
            $strike = isset($shortStrikes[$contract->right->value])
                ? $shortStrikes[$contract->right->value][1] + $contract->strike - $shortStrikes[$contract->right->value][0]
                : $contract->strike;
            $legs[] = new OrderLeg(Contract::option($contract->right, StrikeFinder::nearest($this->market, $this->entryExpiry, $strike), $this->entryExpiry), $view->position->quantity);
        }

        return $legs;
    }

    /**
     * Moves short options to the strike with the given delta, in the same expiry.
     *
     * @param non-empty-list<PositionView> $shorts shorts of one right
     *
     * @return list<OrderLeg>|null
     */
    private function moveShorts(array $shorts, \DateTimeImmutable $expiry, float $delta): ?array
    {
        return $this->moveShortsTo($shorts, StrikeFinder::byDelta($this->market, $shorts[0]->position->contract->right, $expiry, $delta));
    }

    /**
     * @param non-empty-list<PositionView> $shorts shorts of one right and one expiry
     *
     * @return list<OrderLeg>|null null when they already sit at the strike
     */
    private function moveShortsTo(array $shorts, float $strike): ?array
    {
        $legs = [];
        foreach ($shorts as $view) {
            $contract = $view->position->contract;
            if (abs($strike - $contract->strike) < 0.005) {
                continue;
            }
            $legs[] = new OrderLeg($contract, -$view->position->quantity);
            $legs[] = new OrderLeg(Contract::option($contract->right, $strike, $contract->expiry), $view->position->quantity);
        }

        return [] === $legs ? null : $legs;
    }

    /**
     * Long options 5% beyond each naked short, which turns the trade into spreads.
     *
     * @return list<OrderLeg>|null
     */
    private function wings(Trade $trade): ?array
    {
        $legs = [];
        foreach (OptionRight::cases() as $right) {
            $shorts = $trade->shorts($right);
            $net = $this->contracts($trade->longs($right)) - $this->contracts($shorts);
            if ($net >= 0) {
                continue;
            }
            $put = OptionRight::Put === $right;
            $strikes = array_map(static fn (PositionView $view): float => $view->position->contract->strike, $shorts);
            $outer = $put ? min($strikes) : max($strikes);
            $expiry = $shorts[0]->position->contract->expiry;
            $legs[] = new OrderLeg(Contract::option($right, StrikeFinder::nearest($this->market, $expiry, $outer + ($put ? -1 : 1) * self::WING * $this->market->spot()), $expiry), -$net);
        }

        return [] === $legs ? null : $legs;
    }

    /**
     * Sells options against shares at the entry expiry, never on the wrong side of the cost basis.
     *
     * @return list<OrderLeg>|null
     */
    private function coveringLegs(Position $shares, int $lots, float $delta): ?array
    {
        $right = $shares->quantity > 0 ? OptionRight::Call : OptionRight::Put;
        $strike = StrikeFinder::byDelta($this->market, $right, $this->entryExpiry, $delta);
        $strikes = $this->market->strikes($this->entryExpiry);
        if (OptionRight::Call === $right && $strike < $shares->averagePrice) {
            $above = array_filter($strikes, static fn (float $s): bool => $s >= $shares->averagePrice);
            $strike = [] === $above ? end($strikes) : min($above);
        } elseif (OptionRight::Put === $right && $strike > $shares->averagePrice) {
            $below = array_filter($strikes, static fn (float $s): bool => $s <= $shares->averagePrice);
            $strike = [] === $below ? $strikes[0] : max($below);
        }

        return [new OrderLeg(Contract::option($right, $strike, $this->entryExpiry), -$lots)];
    }

    /**
     * @param list<OrderLeg>|null $legs
     */
    private function order(Stance $stance, string $text, ?array $legs): ?Suggestion
    {
        return null === $legs ? null : Suggestion::order($stance, $text, $legs, $this->market);
    }

    // Helpers

    /**
     * @param list<array{Flag, string, list<Suggestion|null>}> $findings
     * @param array<string, string>                            $metrics
     * @param list<string>                                     $contracts
     */
    private function advice(string $title, array $findings, array $metrics, array $contracts = []): Advice
    {
        $flag = Flag::worst(...array_column($findings, 0));
        $suggestions = [];
        foreach ($findings as [$findingFlag, , $found]) {
            if ($findingFlag === $flag) {
                $suggestions = array_values(array_filter($found));
                break;
            }
        }

        return new Advice($flag, $title, array_column($findings, 1), $metrics, $suggestions, $contracts);
    }

    /**
     * @return list<PositionView>
     */
    private function tested(Trade $trade): array
    {
        $threshold = [];
        foreach (OptionRight::cases() as $right) {
            $threshold[$right->value] = max(self::TESTED_DELTA, $this->targetFor($right) + 0.15);
        }
        // Calls covered by shares (puts by short shares) are not at risk when the stock moves through them.
        $covered = match (true) {
            null === $trade->shares => null,
            $trade->shares->position->quantity > 0 => OptionRight::Call,
            default => OptionRight::Put,
        };

        // A straddle starts at the money, so a short of it is tested only once the stock is past a breakeven.
        $straddle = \in_array($trade->label, ['Short straddle', 'Iron butterfly'], true);
        $credit = $straddle ? $trade->openCash / (Contract::MULTIPLIER * max(1, $this->contracts($trade->shorts(OptionRight::Call)))) : 0.0;

        return array_values(array_filter($trade->shorts(), static fn (PositionView $view): bool => $view->position->contract->right !== $covered
            && ($straddle ? $view->quote->intrinsic > $credit : $view->quote->intrinsic > 0 || abs($view->quote->greeks->delta) >= $threshold[$view->position->contract->right->value])));
    }

    /**
     * The naked shorts on the other side of a two-sided trade, or null when the trade is one-sided or has wings.
     *
     * @param list<PositionView> $tested
     *
     * @return list<PositionView>|null
     */
    private function untested(Trade $trade, array $tested): ?array
    {
        if ([] !== $trade->longs() || null !== $trade->shares) {
            return null;
        }
        $testedRight = $tested[0]->position->contract->right;
        // Both sides of an inverted strangle can be tested at once: then no side is untested.
        $other = array_values(array_filter($trade->shorts(OptionRight::Put === $testedRight ? OptionRight::Call : OptionRight::Put), static fn (PositionView $view): bool => !\in_array($view, $tested, true)));

        return [] === $other ? null : $other;
    }

    /**
     * Rolls the untested side of a strangle towards the tested one: halfway while the tested short is out of the money,
     * then to a straddle, or past it to an inverted strangle. Both take more credit and move the tested breakeven out.
     *
     * @param non-empty-list<PositionView> $tested
     *
     * @return list<Suggestion|null> empty when there is no untested side
     */
    private function adjustUntested(Trade $trade, array $tested): array
    {
        $untested = $this->untested($trade, $tested);
        if (null === $untested) {
            return [];
        }
        $delta = abs($tested[0]->quote->greeks->delta);
        if ($delta < 0.50) {
            // Halfway: more credit and less delta, without turning the trade into a straddle.
            $closer = max($this->targetFor($untested[0]->position->contract->right) + 0.05, $delta / 2);

            return [$this->order(Stance::Aggressive, \sprintf('Roll the untested %s to %.2fΔ for more credit', $this->untestedName($untested), $closer), $this->moveShorts($untested, $trade->expiry, $closer))];
        }
        $strike = $tested[0]->position->contract->strike;

        return [
            $this->order(Stance::Aggressive, \sprintf('Roll the untested %s to $%s, the %s\'s strike: a straddle', $this->untestedName($untested), Contract::formatStrike($strike), OptionRight::Call === $tested[0]->position->contract->right ? 'call' : 'put'), $this->moveShortsTo($untested, $strike)),
            $this->invert($trade, $tested[0], $untested),
        ];
    }

    /**
     * @param non-empty-list<PositionView> $untested
     */
    private function untestedName(array $untested): string
    {
        return OptionRight::Put === $untested[0]->position->contract->right ? 'put up' : 'call down';
    }

    /**
     * Rolls the untested shorts past the tested strike: an inverted strangle. At expiry it pays out at least the width
     * between its strikes, so the roll goes only as far as the credit still covers that width, and no further than the
     * strike with the delta of the tested short. The credit counts the open legs only, not what the old shorts earned.
     *
     * @param non-empty-list<PositionView> $untested
     */
    private function invert(Trade $trade, PositionView $tested, array $untested): ?Suggestion
    {
        $right = $untested[0]->position->contract->right;
        $put = OptionRight::Put === $right;
        $expiry = $tested->position->contract->expiry;
        $from = $tested->position->contract->strike;
        $limit = StrikeFinder::byDelta($this->market, $right, $expiry, abs($tested->quote->greeks->delta));
        $contracts = $this->contracts($untested);
        $kept = $trade->openCash;
        foreach ($untested as $view) {
            $kept += $view->position->quantity * $view->position->averagePrice * Contract::MULTIPLIER;
        }

        $strikes = array_filter($this->market->strikes($expiry), static fn (float $strike): bool => $put ? $strike > $from && $strike <= $limit : $strike < $from && $strike >= $limit);
        $best = null;
        foreach ($put ? $strikes : array_reverse($strikes) as $strike) {
            $credit = $kept + Suggestion::price([new OrderLeg(Contract::option($right, $strike, $expiry), -$contracts)], $this->market);
            $width = abs($strike - $from) * Contract::MULTIPLIER * $contracts;
            if ($credit < $width) {
                break;
            }
            $best = [$strike, $credit, $width];
        }
        if (null === $best) {
            return null;
        }
        [$strike, $credit, $width] = $best;

        return $this->order(Stance::Aggressive, \sprintf(
            'Invert: roll the untested %s to $%s (%.2fΔ), past the %s; the %s credit covers the %s width',
            $this->untestedName($untested),
            Contract::formatStrike($strike),
            abs($this->market->quote(Contract::option($right, $strike, $expiry))->greeks->delta),
            $put ? 'call' : 'put',
            self::money($credit),
            self::money($width),
        ), $this->moveShortsTo($untested, $strike));
    }

    /** Listed expiries between two dates, at least 1. */
    private function shiftTo(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $expiries = array_map(static fn (\DateTimeImmutable $date): string => $date->format('Y-m-d'), $this->market->expiries());
        $fromIndex = array_search($from->format('Y-m-d'), $expiries, true);
        $toIndex = array_search($to->format('Y-m-d'), $expiries, true);

        return false === $fromIndex || false === $toIndex ? 1 : max(1, $toIndex - $fromIndex);
    }

    private function usage(): float
    {
        return $this->netLiq > 0 ? $this->margin / $this->netLiq : 1.0;
    }

    /**
     * @param list<PositionView> $views
     */
    private function deltaPct(array $views): float
    {
        return $this->netLiq > 0 ? PortfolioRisk::totals($views)->delta * $this->market->spot() / $this->netLiq : 0.0;
    }

    /** @return array{float, float} */
    private function band(): array
    {
        return $this->game->direction->deltaBand($this->game->goal);
    }

    /** @param list<PositionView> $views */
    private function contracts(array $views): int
    {
        return array_sum(array_map(static fn (PositionView $view): int => abs($view->position->quantity), $views));
    }

    private function title(Trade $trade): string
    {
        if ([] === $trade->options) {
            return \sprintf('%d shares at $%s', $trade->shares->position->quantity, number_format($trade->shares->position->averagePrice, 2));
        }

        return \sprintf('%s, %s, %d DTE', $trade->label, $trade->expiry->format('M j'), $trade->dte);
    }

    private function name(Trade $trade): string
    {
        return [] === $trade->options ? 'shares' : \sprintf('%s %s', $trade->expiry->format('M j'), strtolower($trade->label));
    }

    private function legName(PositionView $view): string
    {
        $contract = $view->position->contract;

        return \sprintf('The short %s %s', Contract::formatStrike($contract->strike), OptionRight::Put === $contract->right ? 'put' : 'call');
    }

    private static function pct(float $value, bool $signed = false, int $decimals = 0): string
    {
        $text = number_format(abs($value) * 100, $decimals).'%';

        return $signed ? ($value < 0 ? '−' : '+').$text : ($value < 0 ? '−'.$text : $text);
    }

    private static function money(float $value, bool $signed = false): string
    {
        $text = '$'.number_format(abs($value), 0);

        return $signed ? ($value < 0 ? '−' : '+').$text : $text;
    }

    /** @param list<string> $items */
    private static function join(array $items): string
    {
        $last = array_pop($items);

        return [] === $items ? (string) $last : implode(', ', $items).' and '.$last;
    }

    private static function multiple(float $value): string
    {
        return number_format($value, 1).'×';
    }
}

<?php

namespace App\Trading;

use App\Market\MarketSnapshot;

/**
 * Fills a multi-leg order at once: buys at the ask, sells at the bid. An order is
 * refused when the account would not meet the margin requirement after the fill.
 */
final class OrderExecutor
{
    public const int MAX_LEGS = 8;

    /**
     * @param list<OrderLeg> $legs
     */
    public static function preview(Portfolio $portfolio, MarketSnapshot $market, Commissions $commissions, array $legs): ExecutionPreview
    {
        $requested = $legs;
        $legs = self::merge($legs);
        $marginBefore = MarginCalculator::requirement($portfolio->positions, $market);
        $rejection = [] === $legs && [] !== $requested ? 'The legs cancel out: there is nothing to trade.' : self::validate($portfolio, $market, $legs);
        if (null !== $rejection) {
            // A contract that is not listed can have no price, such as a strike of 0.
            $legs = [];
        }

        $after = clone $portfolio;
        $fills = [];
        $netCash = 0.0;
        $totalCommission = 0.0;
        foreach ($legs as $leg) {
            $quote = $market->quote($leg->contract);
            $price = $quote->fillPrice($leg->quantity);
            $commission = $commissions->for($leg->contract, $leg->quantity);
            $fills[] = ['leg' => $leg, 'price' => $price, 'commission' => $commission];
            $netCash -= $leg->quantity * $price * $leg->contract->multiplier();
            $totalCommission += $commission;
            $after->apply($leg->contract, $leg->quantity, $price, $commission, FillKind::Trade, 0, $market->state->date);
        }

        $marginAfter = MarginCalculator::requirement($after->positions, $market);
        $netLiquidationAfter = $after->netLiquidation($market);
        if (null === $rejection && $marginAfter > $netLiquidationAfter && $marginAfter > $marginBefore - 0.005) {
            $rejection = sprintf('Not enough buying power: requirement after the order would be $%s, net liquidation $%s.', number_format($marginAfter, 2), number_format($netLiquidationAfter, 2));
        }

        return new ExecutionPreview($fills, $netCash, $totalCommission, $marginBefore, $marginAfter, $netLiquidationAfter, $rejection);
    }

    /**
     * @param list<OrderLeg> $legs
     */
    public static function execute(Portfolio $portfolio, MarketSnapshot $market, Commissions $commissions, array $legs, int $day, int $orderId, FillKind $kind = FillKind::Trade, bool $checkMargin = true): ExecutionPreview
    {
        $preview = self::preview($portfolio, $market, $commissions, $legs);
        if ($checkMargin && !$preview->accepted()) {
            return $preview;
        }

        foreach ($preview->fills as $fill) {
            $portfolio->apply($fill['leg']->contract, $fill['leg']->quantity, $fill['price'], $fill['commission'], $kind, $day, $market->state->date, $orderId);
        }

        return $preview;
    }

    /**
     * Sums legs on the same contract and drops the ones that cancel out.
     *
     * @param list<OrderLeg> $legs
     *
     * @return list<OrderLeg>
     */
    public static function merge(array $legs): array
    {
        $byKey = [];
        foreach ($legs as $leg) {
            $key = $leg->contract->key();
            $byKey[$key] = new OrderLeg($leg->contract, ($byKey[$key]->quantity ?? 0) + $leg->quantity);
        }

        return array_values(array_filter($byKey, static fn (OrderLeg $leg): bool => 0 !== $leg->quantity));
    }

    /**
     * @param list<OrderLeg> $legs
     */
    private static function validate(Portfolio $portfolio, MarketSnapshot $market, array $legs): ?string
    {
        if ([] === $legs) {
            return 'The order has no legs.';
        }
        if (\count($legs) > self::MAX_LEGS) {
            return sprintf('An order has at most %d legs.', self::MAX_LEGS);
        }
        foreach ($legs as $leg) {
            $contract = $leg->contract;
            if ($contract->isStock()) {
                continue;
            }
            if ($contract->expiry <= $market->state->date) {
                return sprintf('The %s series has expired.', $contract->expiry->format('Y-m-d'));
            }
            $held = $portfolio->strikes($contract->expiry);
            if ([] === $held && !\in_array($contract->expiry, $market->expiries())) {
                return sprintf('There is no %s expiry.', $contract->expiry->format('Y-m-d'));
            }
            if (!\in_array($contract->strike, $market->strikes($contract->expiry, $held), true)) {
                return sprintf('There is no %s strike for %s.', Contract::formatStrike($contract->strike), $contract->expiry->format('Y-m-d'));
            }
        }

        return null;
    }
}

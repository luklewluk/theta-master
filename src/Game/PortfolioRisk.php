<?php

namespace App\Game;

use App\Market\MarketSnapshot;
use App\Pricing\Greeks;
use App\Trading\Portfolio;

final class PortfolioRisk
{
    /**
     * @return list<PositionView>
     */
    public static function positions(Portfolio $portfolio, MarketSnapshot $market, bool $full = true): array
    {
        $views = [];
        foreach ($portfolio->sortedPositions() as $position) {
            $quote = $market->quote($position->contract, $full);
            $units = $position->quantity * $position->contract->multiplier();
            $value = $position->marketValue($quote->mid);
            $views[] = new PositionView($position, $quote, $quote->greeks->scale($units), $value, $value - $position->costBasis());
        }

        return $views;
    }

    /**
     * @param list<PositionView> $views
     */
    public static function totals(array $views): Greeks
    {
        $total = new Greeks();
        foreach ($views as $view) {
            $total = $total->add($view->greeks);
        }

        return $total;
    }
}

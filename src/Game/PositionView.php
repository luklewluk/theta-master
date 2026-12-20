<?php

namespace App\Game;

use App\Market\Quote;
use App\Pricing\Greeks;
use App\Trading\Position;

/**
 * An open position with its quote and greeks scaled to the position size.
 */
final readonly class PositionView
{
    public function __construct(
        public Position $position,
        public Quote $quote,
        /** Delta in shares, theta in $ per day, vega in $ per vol point, and so on. */
        public Greeks $greeks,
        public float $marketValue,
        public float $unrealizedPnl,
    ) {
    }
}

<?php

namespace App\Game;

use App\Market\Rng;

/**
 * Fictional company names and tickers.
 */
final class NameGenerator
{
    private const array FIRST = ['Aurora', 'Borealis', 'Cobalt', 'Driftwood', 'Ember', 'Fjord', 'Granite', 'Halcyon', 'Ironbark', 'Juniper', 'Kestrel', 'Lumen', 'Meridian', 'Nimbus', 'Obsidian', 'Pallas', 'Quartzite', 'Riverstone', 'Solstice', 'Tidewater', 'Umbra', 'Vantage', 'Willow', 'Xenith', 'Yarrow', 'Zephyr'];
    private const array SECOND = ['Dynamics', 'Biotech', 'Robotics', 'Semiconductor', 'Energy', 'Logistics', 'Therapeutics', 'Systems', 'Materials', 'Networks', 'Aerospace', 'Foods', 'Analytics', 'Motors'];

    /**
     * @return array{string, string} ticker and company name
     */
    public static function generate(Rng $rng): array
    {
        $first = $rng->pick(self::FIRST);
        $second = $rng->pick(self::SECOND);
        $ticker = strtoupper(substr($first, 0, 2).substr($second, 0, 1).substr($first, -1));

        return [$ticker, "$first $second Inc."];
    }
}

<?php

namespace App\Tests\Game;

use App\Game\RiskAnalyzer;
use App\Pricing\OptionRight;
use App\Tests\Support\CoachFixture;
use App\Trading\OrderLeg;
use PHPUnit\Framework\TestCase;

final class RiskAnalyzerTest extends TestCase
{
    public function testAnIronButterflyMakesMostAtItsShortStrike(): void
    {
        $analysis = $this->analyze([[OptionRight::Put, 95, 1], [OptionRight::Put, 100, -1], [OptionRight::Call, 100, -1], [OptionRight::Call, 105, 1]]);

        $credit = $analysis['order']['netCash'] - $analysis['order']['commission'];
        self::assertEqualsWithDelta($credit, $analysis['stats']['maxProfit'], 0.01);
        self::assertEqualsWithDelta($credit - 500, $analysis['stats']['maxLoss'], 0.01);
    }

    public function testALongStraddleLosesMostAtItsStrike(): void
    {
        $analysis = $this->analyze([[OptionRight::Put, 100, 1], [OptionRight::Call, 100, 1]]);

        self::assertEqualsWithDelta($analysis['order']['netCash'] - $analysis['order']['commission'], $analysis['stats']['maxLoss'], 0.01);
        self::assertNull($analysis['stats']['maxProfit']);
    }

    /**
     * @param list<array{OptionRight, float, int}> $legs right, strike and quantity
     *
     * @return array<string, mixed>
     */
    private function analyze(array $legs): array
    {
        $game = CoachFixture::game();

        return RiskAnalyzer::analyze($game, array_map(static fn (array $leg): OrderLeg => new OrderLeg(CoachFixture::option($game, $leg[0], $leg[1], 45), $leg[2]), $legs), false, 0, 0.0);
    }
}

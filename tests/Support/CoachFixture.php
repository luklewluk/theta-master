<?php

namespace App\Tests\Support;

use App\Coach\StrikeFinder;
use App\Game\Direction;
use App\Game\Game;
use App\Game\GameConfig;
use App\Game\History;
use App\Game\PortfolioRisk;
use App\Game\PositionView;
use App\Game\TradingGoal;
use App\Market\MarketState;
use App\Market\Rng;
use App\Market\TradingCalendar;
use App\Pricing\OptionRight;
use App\Trading\Contract;
use App\Trading\FillKind;
use App\Trading\Portfolio;

/**
 * A game on a fixed market (spot 100, IV 30%, no spread) where positions are opened at chosen prices.
 */
final class CoachFixture
{
    public static function game(TradingGoal $goal = TradingGoal::Income, Direction $direction = Direction::Neutral, float $ivRank = 0.5, ?MarketState $state = null, float $cash = 100_000): Game
    {
        $config = new GameConfig();
        $config->goal = $goal;
        $config->direction = $direction;
        $history = new History();
        // IV rank = (today - low) / (high - low) over the year.
        $history->iv30 = [0.2, 0.4, 0.2 + 0.2 * $ivRank];

        return new Game('test', 1, $config, MarketFixture::parameters(earnings: false), 'TEST', 'Test Inc.', $state ?? MarketFixture::state(), new Portfolio($cash), $history, new Rng(1));
    }

    public static function expiry(Game $game, int $days): \DateTimeImmutable
    {
        return StrikeFinder::expiryNear($game->snapshot(), $days);
    }

    public static function option(Game $game, OptionRight $right, float $strike, int $days): Contract
    {
        $expiry = self::expiry($game, $days);

        return Contract::option($right, StrikeFinder::nearest($game->snapshot(), $expiry, $strike), $expiry);
    }

    /**
     * Opens a position at a price; null opens it at today's mid.
     */
    public static function open(Game $game, Contract $contract, int $quantity, ?float $price = null): void
    {
        $price ??= $game->snapshot()->quote($contract)->mid;
        $game->portfolio->apply($contract, $quantity, $price, 0.0, FillKind::Trade, 0, TradingCalendar::date('2027-01-04'));
    }

    /**
     * @return list<PositionView>
     */
    public static function views(Game $game): array
    {
        return PortfolioRisk::positions($game->portfolio, $game->snapshot());
    }
}

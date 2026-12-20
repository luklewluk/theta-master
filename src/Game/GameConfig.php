<?php

namespace App\Game;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Settings chosen when a game starts. Rates are in percent.
 */
final class GameConfig
{
    /** Historical: a real stock and period, hidden until the game ends. Starting price, volatility and earnings then come from the data. */
    public MarketSource $market = MarketSource::Simulated;

    #[Assert\Range(min: 1_000, max: 100_000_000)]
    public float $startingCash = 100_000;

    /** Empty: a random price. */
    #[Assert\Range(min: 5, max: 5_000)]
    public ?float $startingPrice = null;

    #[Assert\Range(min: 0, max: 20)]
    public float $riskFreeRate = 4.0;

    #[Assert\Range(min: 0, max: 15)]
    public float $dividendYield = 1.0;

    public VolatilityLevel $volatility = VolatilityLevel::Random;

    public bool $earnings = true;

    /** Off: positive cash earns nothing, a negative balance is still charged. */
    public bool $cashInterest = false;

    #[Assert\Range(min: 0, max: 10)]
    public float $commissionPerContract = 0.65;

    #[Assert\Range(min: 0, max: 1)]
    public float $commissionPerShare = 0.0;

    public SpreadWidth $spread = SpreadWidth::Normal;

    /** Trading days; empty: the game lasts until you start a new one or the account is blown. */
    #[Assert\Range(min: 5, max: 2_520)]
    public ?int $gameLength = null;

    public TradingGoal $goal = TradingGoal::Income;

    public Direction $direction = Direction::Neutral;

    /** Delta of the options the coach suggests selling. Empty: the goal's delta. */
    #[Assert\Range(min: 0.05, max: 0.5)]
    public ?float $targetDelta = null;

    /** Same seed, same market. Empty: a random seed. */
    #[Assert\PositiveOrZero]
    public ?int $seed = null;
}

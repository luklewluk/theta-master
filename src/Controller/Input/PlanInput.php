<?php

namespace App\Controller\Input;

use App\Game\Direction;
use App\Game\TradingGoal;
use Symfony\Component\Validator\Constraints as Assert;

final class PlanInput
{
    public TradingGoal $goal = TradingGoal::Income;

    public Direction $direction = Direction::Neutral;

    /** Empty: the goal's delta. */
    #[Assert\Range(min: 0.05, max: 0.5)]
    public ?float $targetDelta = null;
}

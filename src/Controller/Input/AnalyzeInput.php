<?php

namespace App\Controller\Input;

use Symfony\Component\Validator\Constraints as Assert;

final class AnalyzeInput
{
    /** @var list<LegInput> */
    #[Assert\Valid]
    #[Assert\Count(max: 8)]
    public array $legs = [];

    public bool $includePortfolio = false;

    /** Calendar days from today for the extra P&L curve. */
    #[Assert\Range(min: 0, max: 800)]
    public int $daysForward = 0;

    /** Implied vol change in vol points. */
    #[Assert\Range(min: -50, max: 100)]
    public float $volShift = 0.0;
}

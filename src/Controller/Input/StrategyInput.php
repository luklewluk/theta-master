<?php

namespace App\Controller\Input;

use App\Trading\Strategy;
use Symfony\Component\Validator\Constraints as Assert;

final class StrategyInput
{
    public Strategy $strategy = Strategy::LongCall;

    #[Assert\Date]
    public string $expiry = '';

    #[Assert\Date]
    public ?string $backExpiry = null;

    #[Assert\Positive]
    public ?float $center = null;

    #[Assert\Range(min: 1, max: 20)]
    public int $width = 1;

    #[Assert\Range(min: 1, max: 1000)]
    public int $quantity = 1;
}

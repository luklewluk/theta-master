<?php

namespace App\Controller\Input;

use Symfony\Component\Validator\Constraints as Assert;

final class RollInput
{
    /** @var list<string> */
    #[Assert\Count(min: 1, max: 8)]
    #[Assert\All(constraints: [new Assert\Regex('/^[CP]\|\d{4}-\d{2}-\d{2}\|\d+(\.\d+)?$/')])]
    public array $contracts = [];

    /** Listed expiries to move forward; 0 keeps the expiry and only moves the strike. */
    #[Assert\Range(min: 0, max: 20)]
    public int $expiryShift = 1;

    /** Strike steps to move; negative moves down. */
    #[Assert\Range(min: -20, max: 20)]
    public int $strikeShift = 0;
}

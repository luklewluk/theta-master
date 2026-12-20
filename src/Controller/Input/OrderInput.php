<?php

namespace App\Controller\Input;

use Symfony\Component\Validator\Constraints as Assert;

final class OrderInput
{
    /** @var list<LegInput> */
    #[Assert\Valid]
    #[Assert\Count(max: 8)]
    public array $legs = [];
}

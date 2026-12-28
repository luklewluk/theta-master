<?php

namespace App\Controller\Input;

use Symfony\Component\Validator\Constraints as Assert;

final class OrderInput
{
    /** @var list<LegInput> */
    #[Assert\Valid]
    #[Assert\Count(max: 8)]
    public array $legs = [];

    /** {@see \App\Game\Game::round()} of the page. Null from a page loaded before this check existed. */
    public ?string $round = null;
}

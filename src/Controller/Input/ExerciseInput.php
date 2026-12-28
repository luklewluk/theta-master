<?php

namespace App\Controller\Input;

use Symfony\Component\Validator\Constraints as Assert;

final class ExerciseInput
{
    #[Assert\Regex('/^[CP]\|\d{4}-\d{2}-\d{2}\|\d+(\.\d+)?$/')]
    public string $contract = '';

    #[Assert\Positive]
    public int $quantity = 1;

    /** {@see \App\Game\Game::round()} of the page. Null from a page loaded before this check existed. */
    public ?string $round = null;
}

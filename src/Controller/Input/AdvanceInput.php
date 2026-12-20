<?php

namespace App\Controller\Input;

use Symfony\Component\Validator\Constraints as Assert;

final class AdvanceInput
{
    #[Assert\Choice(choices: ['day', 'week', 'month', 'expiry'])]
    public string $mode = 'day';

    /** Trading days to simulate; null runs to the next expiry. */
    public function days(): ?int
    {
        return match ($this->mode) {
            'week' => 5,
            'month' => 21,
            'expiry' => null,
            default => 1,
        };
    }
}

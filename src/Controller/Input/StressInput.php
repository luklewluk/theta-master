<?php

namespace App\Controller\Input;

use Symfony\Component\Validator\Constraints as Assert;

final class StressInput
{
    #[Assert\Choice(choices: ['start', 'cancel'])]
    public string $action = 'start';
}

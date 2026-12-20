<?php

namespace App\Coach;

/**
 * Aggressive keeps more risk for more premium. Defensive takes risk off.
 */
enum Stance: string
{
    case Aggressive = 'aggressive';
    case Neutral = 'neutral';
    case Defensive = 'defensive';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}

<?php

namespace App\Game;

enum MarketSource: string
{
    case Simulated = 'simulated';
    case Historical = 'historical';

    public function label(): string
    {
        return match ($this) {
            self::Simulated => 'Simulated',
            self::Historical => 'Real history, stock and dates hidden',
        };
    }
}

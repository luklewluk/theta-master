<?php

namespace App\Game;

enum SpreadWidth: string
{
    case Mid = 'mid';
    case Tight = 'tight';
    case Normal = 'normal';
    case Wide = 'wide';

    public function factor(): float
    {
        return match ($this) {
            self::Mid => 0.0,
            self::Tight => 0.5,
            self::Normal => 1.0,
            self::Wide => 2.0,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Mid => 'None: trade at model price',
            self::Tight => 'Tight (very liquid)',
            self::Normal => 'Normal',
            self::Wide => 'Wide (illiquid)',
        };
    }
}

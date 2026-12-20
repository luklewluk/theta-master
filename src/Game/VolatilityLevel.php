<?php

namespace App\Game;

use App\Market\Rng;

enum VolatilityLevel: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Random = 'random';

    public function baseVol(Rng $rng): float
    {
        return match ($this) {
            self::Low => $rng->uniform(0.16, 0.22),
            self::Medium => $rng->uniform(0.28, 0.36),
            self::High => $rng->uniform(0.5, 0.65),
            self::Random => exp($rng->uniform(log(0.15), log(0.65))),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Low => 'Low (utility-like, ~19%)',
            self::Medium => 'Medium (large cap tech, ~32%)',
            self::High => 'High (biotech, ~57%)',
            self::Random => 'Random (15% to 65%)',
        };
    }
}

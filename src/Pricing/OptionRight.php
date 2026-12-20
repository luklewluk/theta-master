<?php

namespace App\Pricing;

enum OptionRight: string
{
    case Call = 'C';
    case Put = 'P';

    public function intrinsic(float $spot, float $strike): float
    {
        return max(0.0, self::Call === $this ? $spot - $strike : $strike - $spot);
    }

    public function label(): string
    {
        return self::Call === $this ? 'Call' : 'Put';
    }
}

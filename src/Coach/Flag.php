<?php

namespace App\Coach;

enum Flag: string
{
    case Green = 'green';
    case Yellow = 'yellow';
    case Red = 'red';

    public function label(): string
    {
        return match ($this) {
            self::Green => 'On track',
            self::Yellow => 'Consider',
            self::Red => 'Action required',
        };
    }

    public static function worst(self ...$flags): self
    {
        $worst = self::Green;
        foreach ($flags as $flag) {
            if (self::Red === $flag) {
                return $flag;
            }
            if (self::Yellow === $flag) {
                $worst = $flag;
            }
        }

        return $worst;
    }
}

<?php

namespace App\Market;

/**
 * Hidden market regime. It sets the drift, the long-run volatility and the jump frequency.
 */
enum Regime: string
{
    case Calm = 'calm';
    case Normal = 'normal';
    case Volatile = 'volatile';
    case Crisis = 'crisis';

    /** Annualized drift added to the game's base drift. */
    public function drift(): float
    {
        return match ($this) {
            self::Calm => 0.12,
            self::Normal => 0.03,
            self::Volatile => -0.18,
            self::Crisis => -0.80,
        };
    }

    public function volMultiplier(): float
    {
        return match ($this) {
            self::Calm => 0.75,
            self::Normal => 1.0,
            self::Volatile => 1.45,
            self::Crisis => 2.3,
        };
    }

    public function jumpMultiplier(): float
    {
        return match ($this) {
            self::Calm => 0.4,
            self::Normal => 1.0,
            self::Volatile => 1.8,
            self::Crisis => 4.0,
        };
    }

    /** Mean duration in trading days. */
    public function meanDuration(): int
    {
        return match ($this) {
            self::Calm => 130,
            self::Normal => 90,
            self::Volatile => 40,
            self::Crisis => 12,
        };
    }

    /**
     * Weights of the next regime when this one ends.
     *
     * @return array<string, float>
     */
    public function transitions(): array
    {
        return match ($this) {
            self::Calm => ['normal' => 0.8, 'volatile' => 0.17, 'crisis' => 0.03],
            self::Normal => ['calm' => 0.55, 'volatile' => 0.4, 'crisis' => 0.05],
            self::Volatile => ['normal' => 0.6, 'calm' => 0.15, 'crisis' => 0.25],
            self::Crisis => ['volatile' => 0.7, 'normal' => 0.3],
        };
    }
}

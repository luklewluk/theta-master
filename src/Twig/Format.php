<?php

namespace App\Twig;

use App\Trading\Contract;
use Twig\Attribute\AsTwigFilter;

/**
 * Number formats of the dashboard. Negative numbers use a real minus sign.
 */
final class Format
{
    #[AsTwigFilter('money')]
    public function money(?float $value, int $decimals = 2, bool $signed = false): string
    {
        if (null === $value) {
            return '–';
        }
        $sign = $value < 0 ? '−' : ($signed && $value > 0 ? '+' : '');

        return $sign.'$'.number_format(abs($value), $decimals);
    }

    #[AsTwigFilter('signed')]
    public function signed(?float $value, int $decimals = 2): string
    {
        if (null === $value) {
            return '–';
        }
        $rounded = round($value, $decimals);
        if (0.0 === $rounded) {
            return number_format(0, $decimals);
        }

        return ($rounded < 0 ? '−' : '+').number_format(abs($rounded), $decimals);
    }

    #[AsTwigFilter('num')]
    public function num(?float $value, int $decimals = 2): string
    {
        if (null === $value) {
            return '–';
        }
        $rounded = round($value, $decimals);

        return ($rounded < 0 ? '−' : '').number_format(abs($rounded), $decimals);
    }

    /** A fraction as a percentage: 0.123 is 12.3%. */
    #[AsTwigFilter('pct')]
    public function pct(?float $value, int $decimals = 1, bool $signed = false): string
    {
        if (null === $value) {
            return '–';
        }

        return ($signed ? $this->signed($value * 100, $decimals) : $this->num($value * 100, $decimals)).'%';
    }

    /** Volatility in vol points: 0.341 is 34.1. */
    #[AsTwigFilter('vol')]
    public function vol(?float $value, int $decimals = 1, bool $signed = false): string
    {
        if (null === $value) {
            return '–';
        }

        return $signed ? $this->signed($value * 100, $decimals) : $this->num($value * 100, $decimals);
    }

    #[AsTwigFilter('strike')]
    public function strike(float $value): string
    {
        return Contract::formatStrike($value);
    }

    /** CSS class for the sign of a value. */
    #[AsTwigFilter('tone')]
    public function tone(?float $value, float $epsilon = 0.0): string
    {
        return match (true) {
            null === $value, abs($value) <= $epsilon => 'flat',
            $value > 0 => 'up',
            default => 'down',
        };
    }
}

<?php

namespace App\Market;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Seeded random source. It is serialized with the game, so a seed replays the same market.
 */
final class Rng
{
    private Randomizer $randomizer;
    private ?float $spareNormal = null;

    public function __construct(int $seed)
    {
        $this->randomizer = new Randomizer(new Xoshiro256StarStar($seed));
    }

    public function uniform(float $min = 0.0, float $max = 1.0): float
    {
        return $min + ($max - $min) * $this->randomizer->nextFloat();
    }

    public function int(int $min, int $max): int
    {
        return $this->randomizer->getInt($min, $max);
    }

    public function chance(float $probability): bool
    {
        return $this->randomizer->nextFloat() < $probability;
    }

    /** Standard normal, Box-Muller. */
    public function normal(): float
    {
        if (null !== $this->spareNormal) {
            $value = $this->spareNormal;
            $this->spareNormal = null;

            return $value;
        }

        do {
            $u = $this->randomizer->nextFloat();
        } while ($u <= 0.0);
        $v = $this->randomizer->nextFloat();
        $radius = sqrt(-2.0 * log($u));
        $this->spareNormal = $radius * sin(2 * M_PI * $v);

        return $radius * cos(2 * M_PI * $v);
    }

    /** Knuth's algorithm, for the small daily intensities used here. */
    public function poisson(float $lambda): int
    {
        $limit = exp(-$lambda);
        $count = 0;
        $product = $this->randomizer->nextFloat();
        while ($product > $limit) {
            ++$count;
            $product *= $this->randomizer->nextFloat();
        }

        return $count;
    }

    /**
     * @template T
     *
     * @param array<T> $items
     *
     * @return T
     */
    public function pick(array $items): mixed
    {
        return $items[array_keys($items)[$this->int(0, \count($items) - 1)]];
    }
}

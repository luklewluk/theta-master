<?php

namespace App\Pricing;

/**
 * Value and sensitivities of one option per share, or of a position once scaled.
 *
 * Units: theta, charm, veta and color per calendar day; vega, vanna, vomma, zomma and
 * ultima per 1 volatility point; rho and psi per 1% of rate or dividend yield.
 * Lambda is the elasticity (% change of value per 1% change of spot); it does not
 * add up across positions, so a sum has no lambda.
 */
final readonly class Greeks
{
    public const array FIELDS = ['price', 'delta', 'gamma', 'theta', 'vega', 'rho', 'psi', 'vanna', 'charm', 'vomma', 'veta', 'speed', 'zomma', 'color', 'ultima'];

    public function __construct(
        public float $price = 0.0,
        public float $delta = 0.0,
        public float $gamma = 0.0,
        public float $theta = 0.0,
        public float $vega = 0.0,
        public float $rho = 0.0,
        public float $psi = 0.0,
        public ?float $lambda = null,
        public float $vanna = 0.0,
        public float $charm = 0.0,
        public float $vomma = 0.0,
        public float $veta = 0.0,
        public float $speed = 0.0,
        public float $zomma = 0.0,
        public float $color = 0.0,
        public float $ultima = 0.0,
    ) {
    }

    public static function forStock(float $spot): self
    {
        return new self(price: $spot, delta: 1.0, lambda: 1.0);
    }

    public function scale(float $factor): self
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = $this->{$field} * $factor;
        }

        return new self(...$values, lambda: $this->lambda);
    }

    public function add(self $other): self
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = $this->{$field} + $other->{$field};
        }

        return new self(...$values);
    }

    /**
     * @return array<string, float|null>
     */
    public function toArray(): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $values[$field] = $this->{$field};
        }
        $values['lambda'] = $this->lambda;

        return $values;
    }
}

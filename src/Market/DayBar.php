<?php

namespace App\Market;

final readonly class DayBar
{
    public function __construct(
        public \DateTimeImmutable $date,
        public float $open,
        public float $high,
        public float $low,
        public float $close,
    ) {
    }

    public function scale(float $factor): self
    {
        return new self($this->date, $this->open * $factor, $this->high * $factor, $this->low * $factor, $this->close * $factor);
    }
}

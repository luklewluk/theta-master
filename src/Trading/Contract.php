<?php

namespace App\Trading;

use App\Market\TradingCalendar;
use App\Pricing\OptionRight;

/**
 * The stock, or one option series. Stock quantities are shares, option quantities are contracts of 100 shares.
 */
final readonly class Contract
{
    public const int MULTIPLIER = 100;
    public const string STOCK_KEY = 'STK';

    private function __construct(
        public ?OptionRight $right,
        public ?float $strike,
        public ?\DateTimeImmutable $expiry,
    ) {
    }

    public static function stock(): self
    {
        return new self(null, null, null);
    }

    public static function option(OptionRight $right, float $strike, \DateTimeImmutable $expiry): self
    {
        return new self($right, round($strike, 2), $expiry);
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function fromKey(string $key): self
    {
        if (self::STOCK_KEY === $key) {
            return self::stock();
        }
        if (!preg_match('/^([CP])\|(\d{4}-\d{2}-\d{2})\|(\d+(?:\.\d+)?)$/', $key, $match)) {
            throw new \InvalidArgumentException(sprintf('Invalid contract "%s".', $key));
        }

        return self::option(OptionRight::from($match[1]), (float) $match[3], TradingCalendar::date($match[2]));
    }

    public function key(): string
    {
        if ($this->isStock()) {
            return self::STOCK_KEY;
        }

        return sprintf('%s|%s|%s', $this->right->value, $this->expiry->format('Y-m-d'), self::formatStrike($this->strike));
    }

    public function isStock(): bool
    {
        return null === $this->right;
    }

    public function multiplier(): int
    {
        return $this->isStock() ? 1 : self::MULTIPLIER;
    }

    public function label(string $ticker): string
    {
        if ($this->isStock()) {
            return $ticker;
        }

        return sprintf('%s %s %s %s', $ticker, $this->expiry->format('M j \'y'), self::formatStrike($this->strike), $this->right->value);
    }

    public function intrinsic(float $spot): float
    {
        return $this->isStock() ? $spot : $this->right->intrinsic($spot, $this->strike);
    }

    public static function formatStrike(float $strike): string
    {
        return rtrim(rtrim(number_format($strike, 2, '.', ''), '0'), '.');
    }
}

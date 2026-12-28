<?php

namespace App\Coach;

use App\Game\PositionView;
use App\Pricing\OptionRight;

/**
 * Positions that are managed together: the options of one expiry, a time spread, or shares with the calls or puts they cover.
 */
final readonly class Trade
{
    /**
     * @param list<PositionView> $options
     */
    public function __construct(
        public string $label,
        public array $options,
        public ?PositionView $shares,
        /** The front expiry. */
        public ?\DateTimeImmutable $expiry,
        public int $dte,
        /** Cash received when the options were opened: positive is a credit. */
        public float $openCash,
        /** Cash of closing the options now at the bid and ask. */
        public float $closeCash,
        /** Worst loss at expiry, null for undefined risk or when it is unknown (shares, or shorts of two expiries). */
        public ?float $maxLoss,
        public bool $undefinedRisk,
        public bool $timeSpread,
        /** Best profit at expiry, for a time spread an estimate at its first expiry. Null when it is unbounded or unknown (shares). */
        public ?float $maxProfit = null,
        /** @var list<OptionRight> sides with a short option that nothing covers */
        public array $uncovered = [],
    ) {
    }

    public function isCredit(): bool
    {
        return $this->openCash > 0;
    }

    public function pnl(): float
    {
        return $this->openCash + $this->closeCash;
    }

    /**
     * What a credit trade can make: its max profit at expiry when it is known and positive, otherwise the credit.
     * A ratio spread can make more than its credit, an inverted strangle less.
     */
    public function maxGain(): float
    {
        return null !== $this->maxProfit && $this->maxProfit > 0.005 ? $this->maxProfit : $this->openCash;
    }

    /** A debit trade whose long strikes do not cover its short strikes, such as a double diagonal. */
    public function risksMoreThanTheDebit(): bool
    {
        return !$this->isCredit() && null !== $this->maxLoss && $this->maxLoss > -$this->openCash + 0.005;
    }

    /** A profit of a time spread that risks more than its debit is measured against its peak, a loss against its max loss. */
    private function profitsTowardsPeak(): bool
    {
        return $this->timeSpread && $this->risksMoreThanTheDebit() && $this->pnl() > 0 && $this->maxProfit > 0.005;
    }

    /** P&L as a fraction of what a credit trade can make, or of what a debit trade can lose. */
    public function profitPct(): ?float
    {
        if (abs($this->openCash) <= 0.005 && !$this->risksMoreThanTheDebit()) {
            return null;
        }

        return $this->pnl() / match (true) {
            $this->isCredit() => $this->maxGain(),
            $this->profitsTowardsPeak() => $this->maxProfit,
            $this->risksMoreThanTheDebit() => $this->maxLoss,
            default => -$this->openCash,
        };
    }

    /** What profitPct() is a fraction of: 'debit', 'max loss', 'credit' or 'max profit'. */
    public function profitBase(): string
    {
        return match (true) {
            $this->profitsTowardsPeak() => 'max profit',
            $this->risksMoreThanTheDebit() => 'max loss',
            !$this->isCredit() => 'debit',
            abs($this->maxGain() - $this->openCash) > 0.005 => 'max profit',
            default => 'credit',
        };
    }

    /**
     * @return list<PositionView>
     */
    public function shorts(?OptionRight $right = null): array
    {
        return array_values(array_filter($this->options, static fn (PositionView $view): bool => $view->position->quantity < 0 && (null === $right || $view->position->contract->right === $right)));
    }

    /**
     * @return list<PositionView>
     */
    public function longs(?OptionRight $right = null): array
    {
        return array_values(array_filter($this->options, static fn (PositionView $view): bool => $view->position->quantity > 0 && (null === $right || $view->position->contract->right === $right)));
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        $keys = array_map(static fn (PositionView $view): string => $view->position->contract->key(), $this->options);
        if (null !== $this->shares) {
            $keys[] = $this->shares->position->contract->key();
        }

        return $keys;
    }
}

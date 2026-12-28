<?php

namespace App\Game;

use App\History\Scenario;
use App\Market\CrashPath;
use App\Market\MarketParameters;
use App\Market\MarketSnapshot;
use App\Market\MarketState;
use App\Market\Rng;
use App\Trading\Commissions;
use App\Trading\Portfolio;

/**
 * Everything about one game. Stored in the session.
 */
final class Game
{
    private const int MAX_LOG = 400;

    public int $day = 0;
    public GameStatus $status = GameStatus::Active;
    /** Day of the close that found the account under its margin requirement. */
    public ?int $marginCallDay = null;
    public ?DayReport $lastReport = null;
    /** The market at the previous close, to compare today's surface with yesterday's. */
    public ?MarketState $previousMarket = null;
    public int $nextOrderId = 1;
    /** @var list<LogEntry> */
    public array $log = [];
    public TradingGoal $goal = TradingGoal::Income;
    public Direction $direction = Direction::Neutral;
    /** Overrides the goal's delta. */
    public ?float $targetDelta = null;
    /** The player asked for a crash, and it starts on the next trading day. */
    public bool $crashArmed = false;
    /** The last crash that started. */
    public ?StressTest $stress = null;
    /** Prices of a historical game over the real ones since the last crash, without {@see Scenario::$priceScale}. */
    public float $stressPriceFactor = 1.0;

    public function __construct(
        public readonly string $id,
        public readonly int $seed,
        public readonly GameConfig $config,
        public readonly MarketParameters $params,
        public readonly string $ticker,
        public readonly string $companyName,
        public MarketState $market,
        public readonly Portfolio $portfolio,
        public readonly History $history,
        public readonly Rng $rng,
        /** The real stock behind a historical game. */
        public readonly ?Scenario $scenario = null,
    ) {
        $this->goal = $config->goal;
        $this->direction = $config->direction;
        $this->targetDelta = $config->targetDelta;
    }

    /** Delta of the options the coach suggests selling. */
    public function targetDelta(): float
    {
        return $this->targetDelta ?? $this->goal->targetDelta($this->direction);
    }

    /** One trading day of this game. A page sends it back, so that an old page cannot trade at prices it does not show. */
    public function round(): string
    {
        return $this->id.'.'.$this->day;
    }

    public function snapshot(): MarketSnapshot
    {
        return new MarketSnapshot($this->market, $this->params, $this->config->spread->factor());
    }

    public function commissions(): Commissions
    {
        return new Commissions($this->config->commissionPerContract, $this->config->commissionPerShare);
    }

    public function isActive(): bool
    {
        return GameStatus::Active === $this->status;
    }

    public function isCrashing(): bool
    {
        return null !== $this->stress && $this->day - $this->stress->startDay < CrashPath::length();
    }

    /** A historical game shows its real stock once it is over. */
    public function isRevealed(): bool
    {
        return null !== $this->scenario && !$this->isActive();
    }

    public function log(string $category, string $message): LogEntry
    {
        $entry = new LogEntry($this->day, $this->market->date->format('Y-m-d'), $category, $message);
        $this->log[] = $entry;
        if (\count($this->log) > self::MAX_LOG) {
            $this->log = \array_slice($this->log, -self::MAX_LOG);
        }

        return $entry;
    }

    public function daysLeft(): ?int
    {
        return null === $this->config->gameLength ? null : max(0, $this->config->gameLength - $this->day);
    }
}

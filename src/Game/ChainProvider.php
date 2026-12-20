<?php

namespace App\Game;

use App\Market\Quote;
use App\Pricing\OptionRight;
use App\Trading\Contract;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Option chain of one expiry with full greeks. The market only changes when the day
 * changes, so the chain is cached per game, day and expiry.
 */
final class ChainProvider
{
    public function __construct(
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * @return list<array{strike: float, call: Quote, put: Quote}>
     */
    public function chain(Game $game, \DateTimeImmutable $expiry): array
    {
        $extra = [];
        foreach ($game->portfolio->positions as $position) {
            if ($position->contract->expiry?->format('Y-m-d') === $expiry->format('Y-m-d')) {
                $extra[] = $position->contract->strike;
            }
        }
        sort($extra);
        $key = sprintf('chain.%s.%d.%s.%s', $game->id, $game->day, $expiry->format('Ymd'), md5(implode(',', $extra)));

        return $this->cache->get($key, static function (ItemInterface $item) use ($game, $expiry, $extra): array {
            $item->expiresAfter(3600);
            $market = $game->snapshot();
            $rows = [];
            foreach ($market->strikes($expiry, $extra) as $strike) {
                $rows[] = [
                    'strike' => $strike,
                    'call' => $market->quote(Contract::option(OptionRight::Call, $strike, $expiry), true),
                    'put' => $market->quote(Contract::option(OptionRight::Put, $strike, $expiry), true),
                ];
            }

            return $rows;
        });
    }
}

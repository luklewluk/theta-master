<?php

namespace App\Game;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Keeps the game in the session. The game is stored serialized, so that a game saved by an
 * older version of the code is dropped instead of breaking the session.
 */
final class GameStorage
{
    private const string KEY = 'game';

    public function __construct(
        private readonly RequestStack $requestStack,
    ) {
    }

    public function load(): ?Game
    {
        $data = $this->requestStack->getSession()->get(self::KEY);
        if (!\is_string($data)) {
            return null;
        }

        try {
            $game = unserialize($data);
        } catch (\Throwable) {
            return null;
        }

        return $game instanceof Game ? $game : null;
    }

    public function save(Game $game): void
    {
        $this->requestStack->getSession()->set(self::KEY, serialize($game));
    }
}

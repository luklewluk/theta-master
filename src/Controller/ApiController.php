<?php

namespace App\Controller;

use App\Controller\Input\AnalyzeInput;
use App\Controller\Input\ExerciseInput;
use App\Controller\Input\LegInput;
use App\Controller\Input\OrderInput;
use App\Controller\Input\RollInput;
use App\Controller\Input\StrategyInput;
use App\Game\Game;
use App\Game\GameEngine;
use App\Game\GameStorage;
use App\Game\RiskAnalyzer;
use App\Market\TradingCalendar;
use App\Trading\OrderLeg;
use App\Trading\StrategyBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api', format: 'json')]
final class ApiController extends AbstractController
{
    public function __construct(
        private readonly GameStorage $storage,
        private readonly GameEngine $engine,
    ) {
    }

    #[Route('/analyze', name: 'api_analyze', methods: ['POST'])]
    public function analyze(#[MapRequestPayload] AnalyzeInput $input): JsonResponse
    {
        return $this->json(RiskAnalyzer::analyze($this->game(), LegInput::toLegs($input->legs), $input->includePortfolio, $input->daysForward, $input->volShift));
    }

    #[Route('/order', name: 'api_order', methods: ['POST'])]
    public function order(#[MapRequestPayload] OrderInput $input): JsonResponse
    {
        $game = $this->game();
        if (null !== $input->round && $game->round() !== $input->round) {
            return $this->oldPage();
        }
        $result = $this->engine->placeOrder($game, LegInput::toLegs($input->legs));
        if (!$result->accepted()) {
            return $this->json(['filled' => false, 'message' => $result->rejection], 422);
        }

        $this->storage->save($game);
        $message = end($game->log)->message;
        $this->addFlash('success', $message);

        return $this->json(['filled' => true, 'message' => $message]);
    }

    #[Route('/exercise', name: 'api_exercise', methods: ['POST'])]
    public function exercise(#[MapRequestPayload] ExerciseInput $input): JsonResponse
    {
        $game = $this->game();
        if (null !== $input->round && $game->round() !== $input->round) {
            return $this->oldPage();
        }
        $error = $this->engine->exercise($game, $input->contract, $input->quantity);
        if (null !== $error) {
            return $this->json(['message' => $error], 422);
        }

        $this->storage->save($game);
        $this->addFlash('success', sprintf('Exercised %d contract(s).', $input->quantity));

        return $this->json(['message' => 'Exercised.']);
    }

    #[Route('/strategy', name: 'api_strategy', methods: ['POST'])]
    public function strategy(#[MapRequestPayload] StrategyInput $input): JsonResponse
    {
        $game = $this->game();
        $legs = StrategyBuilder::build(
            $input->strategy,
            $game->snapshot(),
            TradingCalendar::date($input->expiry),
            null === $input->backExpiry ? null : TradingCalendar::date($input->backExpiry),
            $input->center,
            $input->width,
            $input->quantity,
        );

        return $this->json(['legs' => array_map(static fn (OrderLeg $leg): array => $leg->toArray(), $legs)]);
    }

    #[Route('/roll', name: 'api_roll', methods: ['POST'])]
    public function roll(#[MapRequestPayload] RollInput $input): JsonResponse
    {
        $game = $this->game();
        $legs = StrategyBuilder::roll($game->portfolio, $game->snapshot(), $input->contracts, $input->expiryShift, $input->strikeShift);

        return $this->json(['legs' => array_map(static fn (OrderLeg $leg): array => $leg->toArray(), $legs)]);
    }

    private function game(): Game
    {
        return $this->storage->load() ?? throw new ConflictHttpException('There is no game in this session. Start a new game.');
    }

    private function oldPage(): JsonResponse
    {
        return $this->json(['message' => 'The game has moved on since this page was loaded. Reload the page.'], 409);
    }
}

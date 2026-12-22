<?php

namespace App\Controller;

use App\Controller\Input\AdvanceInput;
use App\Controller\Input\PlanInput;
use App\Controller\Input\StressInput;
use App\Game\DashboardBuilder;
use App\Game\Direction;
use App\Game\GameConfig;
use App\Game\GameEngine;
use App\Game\GameStorage;
use App\Game\MarketSource;
use App\Game\SpreadWidth;
use App\Game\TradingGoal;
use App\Game\VolatilityLevel;
use App\History\HistoricalDataUnavailable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

final class GameController extends AbstractController
{
    public function __construct(
        private readonly GameStorage $storage,
        private readonly GameEngine $engine,
        private readonly DashboardBuilder $dashboard,
    ) {
    }

    #[Route('/', name: 'app_dashboard', methods: ['GET'])]
    public function dashboard(Request $request): Response
    {
        $game = $this->storage->load();
        if (null === $game) {
            return $this->redirectToRoute('app_new');
        }

        return $this->render('game/dashboard.html.twig', $this->dashboard->build($game, $request->query->getString('expiry') ?: null));
    }

    #[Route('/new', name: 'app_new', methods: ['GET'])]
    public function new(): Response
    {
        return $this->renderSetup(new GameConfig());
    }

    #[Route('/new', name: 'app_create', methods: ['POST'])]
    public function create(#[MapRequestPayload] GameConfig $config): Response
    {
        try {
            $game = $this->engine->newGame($config);
        } catch (HistoricalDataUnavailable $exception) {
            return $this->renderSetup($config, $exception->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->storage->save($game);

        return $this->redirectToRoute('app_dashboard', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/end', name: 'app_end', methods: ['POST'])]
    public function end(): Response
    {
        $game = $this->storage->load();
        if (null === $game) {
            return $this->redirectToRoute('app_new', status: Response::HTTP_SEE_OTHER);
        }

        $this->engine->end($game);
        $this->storage->save($game);

        return $this->redirectToRoute('app_dashboard', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/plan', name: 'app_plan', methods: ['POST'])]
    public function plan(#[MapRequestPayload] PlanInput $input): Response
    {
        $game = $this->storage->load();
        if (null === $game) {
            return $this->redirectToRoute('app_new', status: Response::HTTP_SEE_OTHER);
        }

        $game->goal = $input->goal;
        $game->direction = $input->direction;
        $game->targetDelta = $input->targetDelta;
        $this->storage->save($game);

        return $this->redirectToRoute('app_dashboard', status: Response::HTTP_SEE_OTHER);
    }

    #[Route('/stress', name: 'app_stress', methods: ['POST'])]
    public function stress(#[MapRequestPayload] StressInput $input): Response
    {
        $game = $this->storage->load();
        if (null === $game) {
            return $this->redirectToRoute('app_new', status: Response::HTTP_SEE_OTHER);
        }

        'cancel' === $input->action ? $this->engine->cancelCrash($game) : $this->engine->armCrash($game);
        $this->storage->save($game);

        return $this->redirectToRoute('app_dashboard', status: Response::HTTP_SEE_OTHER);
    }

    private function renderSetup(GameConfig $config, ?string $error = null, int $status = Response::HTTP_OK): Response
    {
        return $this->render('game/new.html.twig', [
            'config' => $config,
            'error' => $error,
            'marketSources' => MarketSource::cases(),
            'goals' => TradingGoal::cases(),
            'directions' => Direction::cases(),
            'volatilityLevels' => VolatilityLevel::cases(),
            'spreadWidths' => SpreadWidth::cases(),
            'hasGame' => null !== $this->storage->load(),
        ], new Response(status: $status));
    }

    #[Route('/advance', name: 'app_advance', methods: ['POST'])]
    public function advance(#[MapRequestPayload] AdvanceInput $input): Response
    {
        $game = $this->storage->load();
        if (null === $game) {
            return $this->redirectToRoute('app_new', status: Response::HTTP_SEE_OTHER);
        }

        $this->engine->advance($game, $input->days());
        $this->storage->save($game);
        // Shown once: the page reloads after an order, and the report would then read as if the day passed after it.
        $this->addFlash('day_report', true);

        return $this->redirectToRoute('app_dashboard', status: Response::HTTP_SEE_OTHER);
    }
}

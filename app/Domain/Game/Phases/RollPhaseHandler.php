<?php

namespace App\Domain\Game\Phases;

use App\Domain\Game\Services\RollService;
use App\Domain\Game\Strategies\GameModeStrategyResolver;
use App\Models\Game;
use App\Models\GamePlayer;

class RollPhaseHandler implements GamePhaseHandler
{
    public function __construct(
        private readonly GameModeStrategyResolver $strategyResolver,
        private readonly RollService $rollService,
    ) {}

    /**
     * Execute the dice roll and advance the game to the next turn.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handle(Game $game, GamePlayer $player, array $payload = []): void
    {
        $this->rollService->roll($game, $player);

        $game->refresh();
        $strategy = $this->strategyResolver->resolve($game->mode);

        if ($strategy->resolveVictory($game, $player)) {
            return;
        }

        $strategy->endTurn($game, $player);
    }
}

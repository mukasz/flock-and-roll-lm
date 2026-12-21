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

        // NOTE: Once win-condition checks are introduced, resolve victory before calling endTurn().
        $strategy = $this->strategyResolver->resolve($game->mode);
        $strategy->endTurn($game, $player);
    }
}

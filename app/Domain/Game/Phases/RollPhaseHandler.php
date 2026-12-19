<?php

namespace App\Domain\Game\Phases;

use App\Domain\Game\Strategies\GameModeStrategyResolver;
use App\Models\Game;
use App\Models\GamePlayer;

class RollPhaseHandler implements GamePhaseHandler
{
    public function __construct(
        private readonly GameModeStrategyResolver $strategyResolver,
    ) {}

    /**
     * Stub roll phase handler: record a fixed sheep/pig roll and end the current turn.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handle(Game $game, GamePlayer $player, array $payload = []): void
    {
        $state = $game->state ?? [];
        $state['last_roll'] = [
            'green' => 'sheep',
            'red' => 'pig',
            'seat' => $player->seat,
            'turn' => $game->turn_count,
        ];

        $game->update([
            'state' => $state,
        ]);

        // NOTE: Once win-condition checks are introduced, resolve victory before calling endTurn().
        $strategy = $this->strategyResolver->resolve($game->mode);
        $strategy->endTurn($game, $player);
    }
}

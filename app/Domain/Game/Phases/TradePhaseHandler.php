<?php

namespace App\Domain\Game\Phases;

use App\Domain\Game\Enums\TurnPhase;
use App\Models\Game;
use App\Models\GamePlayer;

class TradePhaseHandler implements GamePhaseHandler
{
    /**
     * Stub trade phase handler: ignore trade payload and advance to the roll phase.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handle(Game $game, GamePlayer $player, array $payload = []): void
    {
        $game->update([
            'phase' => TurnPhase::Roll,
        ]);
    }
}

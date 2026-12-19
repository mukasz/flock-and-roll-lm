<?php

namespace App\Domain\Game\Phases;

use App\Models\Game;
use App\Models\GamePlayer;

interface GamePhaseHandler
{
    /**
     * Handle advancing the game out of the current turn phase.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handle(Game $game, GamePlayer $player, array $payload = []): void;
}

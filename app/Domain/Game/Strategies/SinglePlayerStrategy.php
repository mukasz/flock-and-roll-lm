<?php

namespace App\Domain\Game\Strategies;

use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Models\Game;
use App\Models\User;

class SinglePlayerStrategy implements GameModeStrategy
{
    /**
     * Get the game mode handled by this strategy.
     */
    public function mode(): GameMode
    {
        return GameMode::Single;
    }

    /**
     * Get the initial status for a newly created single-player game.
     */
    public function initialStatus(): GameStatus
    {
        return GameStatus::InProgress;
    }

    /**
     * Get the initial JSONB state for a newly created single-player game.
     *
     * @return array<string, mixed>
     */
    public function initialState(): array
    {
        return [
            'last_roll' => null,
        ];
    }

    /**
     * Create the single human player at seat 1.
     */
    public function createPlayers(Game $game, User $creator): void
    {
        $game->players()->create([
            'user_id' => $creator->id,
            'seat' => 1,
            'is_ai' => false,
            'result' => null,
        ]);
    }
}

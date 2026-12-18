<?php

namespace App\Domain\Game\Strategies;

use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Models\Game;
use App\Models\User;

interface GameModeStrategy
{
    /**
     * Get the game mode handled by this strategy.
     */
    public function mode(): GameMode;

    /**
     * Get the initial status for a newly created game.
     */
    public function initialStatus(): GameStatus;

    /**
     * Get the initial JSONB state for a newly created game.
     *
     * @return array<string, mixed>
     */
    public function initialState(): array;

    /**
     * Create the initial player records for the game.
     */
    public function createPlayers(Game $game, User $creator): void;
}

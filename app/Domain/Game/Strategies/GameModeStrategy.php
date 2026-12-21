<?php

namespace App\Domain\Game\Strategies;

use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Models\Game;
use App\Models\GamePlayer;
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

    /**
     * Abandon the game for the given player according to the mode rules.
     */
    public function abandon(Game $game, GamePlayer $player): void;

    /**
     * Check and apply the win condition for the given player according to mode rules.
     *
     * Returns true when victory ended the game (stopping further phase/turn transitions).
     */
    public function resolveVictory(Game $game, GamePlayer $player): bool;

    /**
     * Finish the current turn and advance the game state according to mode rules.
     */
    public function endTurn(Game $game, GamePlayer $player): void;
}

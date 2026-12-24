<?php

namespace App\Domain\Game\Strategies;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;

class AiGameStrategy implements GameModeStrategy
{
    public function __construct(
        private readonly PvpGameStrategy $pvpStrategy,
    ) {}

    /**
     * Get the game mode handled by this strategy.
     */
    public function mode(): GameMode
    {
        return GameMode::Ai;
    }

    /**
     * Get the initial status for a newly created AI game.
     */
    public function initialStatus(): GameStatus
    {
        return GameStatus::InProgress;
    }

    /**
     * Get the initial JSONB state with a full bank and starting rabbits for human (seat 1) and bot (seat 2).
     *
     * @return array<string, mixed>
     */
    public function initialState(): array
    {
        return GameState::initial([1, 2])->toArray();
    }

    /**
     * Create the human player at seat 1 and the AI bot at seat 2.
     */
    public function createPlayers(Game $game, User $creator): void
    {
        $game->players()->create([
            'user_id' => $creator->id,
            'seat' => 1,
            'is_ai' => false,
            'result' => null,
        ]);

        $game->players()->create([
            'user_id' => null,
            'seat' => 2,
            'is_ai' => true,
            'result' => null,
        ]);
    }

    /**
     * Abandon the AI game by reusing the multi-player abandon logic.
     */
    public function abandon(Game $game, GamePlayer $player): void
    {
        $this->pvpStrategy->abandon($game, $player);
    }

    /**
     * Check and apply the win condition by reusing the multi-player victory resolution.
     */
    public function resolveVictory(Game $game, GamePlayer $player): bool
    {
        return $this->pvpStrategy->resolveVictory($game, $player);
    }

    /**
     * Advance the active seat cyclically between players by reusing PvP turn rotation.
     */
    public function endTurn(Game $game, GamePlayer $player): void
    {
        $this->pvpStrategy->endTurn($game, $player);
    }
}

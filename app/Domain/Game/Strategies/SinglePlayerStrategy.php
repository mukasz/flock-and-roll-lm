<?php

namespace App\Domain\Game\Strategies;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Models\Game;
use App\Models\GamePlayer;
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
        return GameState::initial([1])->toArray();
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

    /**
     * Mark the single-player game as abandoned and record a loss for the player.
     */
    public function abandon(Game $game, GamePlayer $player): void
    {
        $game->update([
            'status' => GameStatus::Abandoned,
        ]);

        $player->update([
            'result' => GameResult::Loss,
        ]);
    }

    /**
     * Finish the single-player game with a win when the player completes the five farm animals.
     */
    public function resolveVictory(Game $game, GamePlayer $player): bool
    {
        $state = GameState::fromArray($game->state ?? []);

        if (! $state->hasSeat($player->seat) || ! $state->hasWinningHerd($player->seat)) {
            return false;
        }

        $state->appendLog([
            'turn' => $game->turn_count,
            'seat' => $player->seat,
            'type' => 'win',
            'summary' => "Tura {$game->turn_count} (Miejsce {$player->seat}): Zwycięstwo! Skompletowano całe stado.",
        ]);

        $game->update([
            'status' => GameStatus::Finished,
            'state' => $state->toArray(),
        ]);

        $player->update([
            'result' => GameResult::Win,
        ]);

        return true;
    }

    /**
     * Advance a single-player game to the next turn in the trade phase.
     */
    public function endTurn(Game $game, GamePlayer $player): void
    {
        $game->update([
            'turn_count' => $game->turn_count + 1,
            'phase' => TurnPhase::Trade,
        ]);
    }
}

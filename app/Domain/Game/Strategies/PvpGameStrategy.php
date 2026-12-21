<?php

namespace App\Domain\Game\Strategies;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Exceptions\CannotAdvancePhaseException;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;

class PvpGameStrategy implements GameModeStrategy
{
    /**
     * Get the game mode handled by this strategy.
     */
    public function mode(): GameMode
    {
        return GameMode::Pvp;
    }

    /**
     * Get the initial status for a newly created PvP room.
     */
    public function initialStatus(): GameStatus
    {
        return GameStatus::Waiting;
    }

    /**
     * Get the initial JSONB state with a full bank and the host's starting rabbit at seat 1.
     *
     * @return array<string, mixed>
     */
    public function initialState(): array
    {
        return GameState::initial([1])->toArray();
    }

    /**
     * Create the host player record at seat 1.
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
     * Abandon a PvP room: host closes the waiting room; a non-host only records a loss for themselves.
     */
    public function abandon(Game $game, GamePlayer $player): void
    {
        $state = GameState::fromArray($game->state ?? []);

        if ($game->status === GameStatus::Waiting && $player->seat !== 1) {
            $state->appendLog([
                'turn' => $game->turn_count,
                'seat' => $player->seat,
                'type' => 'abandon',
                'summary' => "Miejsce {$player->seat}: Gracz opuścił poczekalnię.",
            ]);

            $game->update([
                'state' => $state->toArray(),
            ]);

            $player->update([
                'result' => GameResult::Loss,
            ]);

            return;
        }

        $state->appendLog([
            'turn' => $game->turn_count,
            'seat' => $player->seat,
            'type' => 'abandon',
            'summary' => "Miejsce {$player->seat}: Gra została opuszczona.",
        ]);

        $game->update([
            'status' => GameStatus::Abandoned,
            'state' => $state->toArray(),
        ]);

        $player->update([
            'result' => GameResult::Loss,
        ]);
    }

    /**
     * Check and apply the PvP win condition (implemented in a later M4 task).
     */
    public function resolveVictory(Game $game, GamePlayer $player): bool
    {
        return false;
    }

    /**
     * Reject turn advancement until PvP gameplay turns are enabled in M4.
     */
    public function endTurn(Game $game, GamePlayer $player): void
    {
        throw CannotAdvancePhaseException::forStatus($game->status);
    }
}

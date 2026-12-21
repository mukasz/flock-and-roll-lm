<?php

namespace App\Domain\Game\Strategies;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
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
     * Abandon a PvP room: host closes the waiting room; a non-host leaves and frees their seat.
     */
    public function abandon(Game $game, GamePlayer $player): void
    {
        $state = GameState::fromArray($game->state ?? []);

        if ($game->status === GameStatus::Waiting && $player->seat !== 1) {
            $state->removeSeat($player->seat);
            $state->appendLog([
                'turn' => $game->turn_count,
                'seat' => $player->seat,
                'type' => 'abandon',
                'summary' => "Miejsce {$player->seat}: Gracz opuścił poczekalnię.",
            ]);

            $game->update([
                'state' => $state->toArray(),
            ]);

            $player->delete();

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
     * Check and apply the PvP win condition: winner gets Win, remaining active players get Loss.
     */
    public function resolveVictory(Game $game, GamePlayer $player): bool
    {
        if ($game->status !== GameStatus::InProgress) {
            return false;
        }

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

        $game->players()
            ->where('id', '!=', $player->id)
            ->whereNull('result')
            ->update([
                'result' => GameResult::Loss->value,
            ]);

        return true;
    }

    /**
     * Advance the active PvP seat cyclically and increment turn_count after a full round.
     */
    public function endTurn(Game $game, GamePlayer $player): void
    {
        if ($game->status !== GameStatus::InProgress) {
            throw CannotAdvancePhaseException::forStatus($game->status);
        }

        /** @var list<int> $activeSeats */
        $activeSeats = $game->players()
            ->whereNull('result')
            ->orderBy('seat')
            ->pluck('seat')
            ->map(static fn (mixed $seat): int => (int) $seat)
            ->values()
            ->all();

        if ($activeSeats === []) {
            throw CannotAdvancePhaseException::forStatus($game->status);
        }

        $currentIndex = array_search($game->current_seat, $activeSeats, true);

        if ($currentIndex === false || $currentIndex >= count($activeSeats) - 1) {
            $nextSeat = $activeSeats[0];
            $nextTurnCount = $game->turn_count + 1;
        } else {
            $nextSeat = $activeSeats[$currentIndex + 1];
            $nextTurnCount = $game->turn_count;
        }

        $game->update([
            'current_seat' => $nextSeat,
            'phase' => TurnPhase::Trade,
            'turn_count' => $nextTurnCount,
        ]);
    }
}

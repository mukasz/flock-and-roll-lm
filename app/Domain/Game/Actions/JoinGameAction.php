<?php

namespace App\Domain\Game\Actions;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Exceptions\CannotJoinGameException;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class JoinGameAction
{
    public const int MAX_PLAYERS = 5;

    /**
     * Atomically join an existing PvP waiting room by invite code.
     *
     * @throws CannotJoinGameException
     */
    public function execute(string $code, User $user): Game
    {
        $normalizedCode = Str::upper(trim($code));

        return DB::transaction(function () use ($normalizedCode, $user): Game {
            $lockedGame = $this->lockGameByCode($normalizedCode);

            $this->ensureJoinable($lockedGame);

            $existingPlayer = $lockedGame->players()
                ->where('user_id', $user->id)
                ->first();

            if ($existingPlayer instanceof GamePlayer) {
                if ($existingPlayer->result !== null) {
                    throw CannotJoinGameException::alreadyLeft();
                }

                return $lockedGame;
            }

            $seat = $this->nextAvailableSeat($lockedGame);

            $this->addPlayerToState($lockedGame, $seat, $user);

            $lockedGame->players()->create([
                'user_id' => $user->id,
                'seat' => $seat,
                'is_ai' => false,
                'result' => null,
            ]);

            return $lockedGame;
        });
    }

    /**
     * Fetch and pessimistically lock the game row by normalized code.
     *
     * @throws CannotJoinGameException
     */
    private function lockGameByCode(string $code): Game
    {
        $game = Game::query()
            ->where('code', $code)
            ->lockForUpdate()
            ->first();

        if (! $game instanceof Game) {
            throw CannotJoinGameException::notFound();
        }

        return $game;
    }

    /**
     * Ensure the room supports link-based joining in its current mode and status.
     *
     * @throws CannotJoinGameException
     */
    private function ensureJoinable(Game $game): void
    {
        if ($game->mode !== GameMode::Pvp) {
            throw CannotJoinGameException::forMode($game->mode);
        }

        if ($game->status !== GameStatus::Waiting) {
            throw CannotJoinGameException::forStatus($game->status);
        }
    }

    /**
     * Find the lowest unused seat number within the room's player limit.
     *
     * @throws CannotJoinGameException
     */
    private function nextAvailableSeat(Game $game): int
    {
        /** @var list<int> $takenSeats */
        $takenSeats = $game->players()
            ->pluck('seat')
            ->map(static fn (mixed $seat): int => (int) $seat)
            ->all();

        for ($seat = 1; $seat <= self::MAX_PLAYERS; $seat++) {
            if (! in_array($seat, $takenSeats, true)) {
                return $seat;
            }
        }

        throw CannotJoinGameException::roomFull(self::MAX_PLAYERS);
    }

    /**
     * Add the joining player's seat and log entry to the game's JSONB state.
     */
    private function addPlayerToState(Game $game, int $seat, User $user): void
    {
        $state = GameState::fromArray($game->state ?? []);
        $state->addSeat($seat);
        $state->appendLog([
            'turn' => $game->turn_count,
            'seat' => $seat,
            'type' => 'join',
            'summary' => "Miejsce {$seat}: {$user->name} dołączył do pokoju.",
        ]);

        $game->update([
            'state' => $state->toArray(),
        ]);
    }
}

<?php

namespace App\Domain\Game\Actions;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Exceptions\CannotStartGameException;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class StartGameAction
{
    public const int MIN_PLAYERS = 2;

    public const int MAX_PLAYERS = 5;

    /**
     * Start a waiting PvP room by host (seat 1) inside a pessimistic-locked transaction.
     *
     * @throws AuthorizationException
     * @throws CannotStartGameException
     */
    public function execute(Game $game, User $user): void
    {
        DB::transaction(function () use ($game, $user): void {
            $lockedGame = $this->lockGame($game->id);
            $player = $this->findAuthorizedPlayer($lockedGame, $user);

            $this->ensureStartable($lockedGame, $player);

            $activePlayers = $this->activePlayers($lockedGame);
            $this->ensureValidPlayerCount($activePlayers->count());

            $state = GameState::fromArray($lockedGame->state ?? []);
            $this->ensureSeatsInitialized($state, $activePlayers);

            $state->appendLog([
                'turn' => 1,
                'seat' => 1,
                'type' => 'start',
                'summary' => "Gra rozpoczęta ({$activePlayers->count()} graczy).",
            ]);

            $lockedGame->update([
                'status' => GameStatus::InProgress,
                'current_seat' => 1,
                'phase' => TurnPhase::Trade,
                'turn_count' => 1,
                'state' => $state->toArray(),
            ]);
        });
    }

    /**
     * Fetch and pessimistically lock the game row.
     */
    private function lockGame(int $gameId): Game
    {
        return Game::query()
            ->whereKey($gameId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Find the participant record or throw an authorization exception.
     *
     * @throws AuthorizationException
     */
    private function findAuthorizedPlayer(Game $game, User $user): GamePlayer
    {
        $player = $game->players()
            ->where('user_id', $user->id)
            ->first();

        if (! $player instanceof GamePlayer) {
            throw new AuthorizationException('Nie jesteś uczestnikiem tej gry.');
        }

        return $player;
    }

    /**
     * Ensure the game is a waiting PvP room and the acting player is the host.
     *
     * @throws CannotStartGameException
     */
    private function ensureStartable(Game $game, GamePlayer $player): void
    {
        if ($game->mode !== GameMode::Pvp) {
            throw CannotStartGameException::forMode($game->mode);
        }

        if ($game->status !== GameStatus::Waiting) {
            throw CannotStartGameException::forStatus($game->status);
        }

        if ($player->seat !== 1) {
            throw CannotStartGameException::onlyHost();
        }
    }

    /**
     * Fetch active participants ordered by seat number.
     *
     * @return Collection<int, GamePlayer>
     */
    private function activePlayers(Game $game): Collection
    {
        return $game->players()
            ->whereNull('result')
            ->orderBy('seat')
            ->get();
    }

    /**
     * Ensure the room has between MIN_PLAYERS and MAX_PLAYERS active participants.
     *
     * @throws CannotStartGameException
     */
    private function ensureValidPlayerCount(int $count): void
    {
        if ($count < self::MIN_PLAYERS) {
            throw CannotStartGameException::notEnoughPlayers(self::MIN_PLAYERS);
        }

        if ($count > self::MAX_PLAYERS) {
            throw CannotStartGameException::tooManyPlayers(self::MAX_PLAYERS);
        }
    }

    /**
     * Ensure every active participant already has an initialized seat in game state.
     *
     * Starting rabbits are granted from the bank on room creation and join; never double-grant here.
     *
     * @param  Collection<int, GamePlayer>  $activePlayers
     */
    private function ensureSeatsInitialized(GameState $state, Collection $activePlayers): void
    {
        foreach ($activePlayers as $activePlayer) {
            if (! $state->hasSeat($activePlayer->seat)) {
                $state->addSeat($activePlayer->seat);
            }
        }
    }
}

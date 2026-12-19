<?php

namespace App\Domain\Game\Actions;

use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Exceptions\CannotAdvancePhaseException;
use App\Domain\Game\Phases\GamePhaseResolver;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class AdvancePhaseAction
{
    public function __construct(
        private readonly GamePhaseResolver $phaseResolver,
    ) {}

    /**
     * Advance the current turn phase for the active participant inside a transaction.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws AuthorizationException
     * @throws CannotAdvancePhaseException
     */
    public function execute(Game $game, User $user, array $payload = []): void
    {
        DB::transaction(function () use ($game, $user, $payload): void {
            $lockedGame = $this->lockGame($game->id);
            $player = $this->findAuthorizedPlayer($lockedGame, $user);

            $this->ensureInProgress($lockedGame);
            $this->ensurePlayerActive($player);
            $this->ensurePlayerTurn($lockedGame, $player);

            $this->phaseResolver->resolve($lockedGame->phase)->handle($lockedGame, $player, $payload);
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
     * Ensure the game is currently in progress.
     *
     * @throws CannotAdvancePhaseException
     */
    private function ensureInProgress(Game $game): void
    {
        if ($game->status !== GameStatus::InProgress) {
            throw CannotAdvancePhaseException::forStatus($game->status);
        }
    }

    /**
     * Ensure the participant has not already finished or abandoned the game.
     *
     * @throws CannotAdvancePhaseException
     */
    private function ensurePlayerActive(GamePlayer $player): void
    {
        if ($player->result !== null) {
            throw CannotAdvancePhaseException::playerAlreadyFinished();
        }
    }

    /**
     * Ensure it is currently the given player's turn.
     *
     * @throws CannotAdvancePhaseException
     */
    private function ensurePlayerTurn(Game $game, GamePlayer $player): void
    {
        if ($game->current_seat !== $player->seat) {
            throw CannotAdvancePhaseException::notPlayerTurn();
        }
    }
}

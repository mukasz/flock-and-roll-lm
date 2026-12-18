<?php

namespace App\Domain\Game\Actions;

use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Exceptions\CannotAbandonGameException;
use App\Domain\Game\Strategies\GameModeStrategyResolver;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class AbandonGameAction
{
    public function __construct(
        private readonly GameModeStrategyResolver $strategyResolver,
    ) {}

    /**
     * Abandon the given game for the participating user inside a transaction.
     *
     * @throws AuthorizationException
     * @throws CannotAbandonGameException
     */
    public function execute(Game $game, User $user): void
    {
        DB::transaction(function () use ($game, $user): void {
            $lockedGame = $this->lockGame($game->id);
            $player = $this->findAuthorizedPlayer($lockedGame, $user);

            $this->ensureAbandonable($lockedGame);

            $strategy = $this->strategyResolver->resolve($lockedGame->mode);
            $strategy->abandon($lockedGame, $player);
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
     * Ensure the game is in a status that allows abandoning.
     *
     * @throws CannotAbandonGameException
     */
    private function ensureAbandonable(Game $game): void
    {
        if (! in_array($game->status, [GameStatus::InProgress, GameStatus::Waiting], true)) {
            throw CannotAbandonGameException::forStatus($game->status);
        }
    }
}

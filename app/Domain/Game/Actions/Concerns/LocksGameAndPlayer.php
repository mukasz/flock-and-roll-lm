<?php

namespace App\Domain\Game\Actions\Concerns;

use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

trait LocksGameAndPlayer
{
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
}

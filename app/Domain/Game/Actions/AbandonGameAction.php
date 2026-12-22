<?php

namespace App\Domain\Game\Actions;

use App\Domain\Game\Actions\Concerns\LocksGameAndPlayer;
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
    use LocksGameAndPlayer;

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
            $this->ensurePlayerActive($player);

            $strategy = $this->strategyResolver->resolve($lockedGame->mode);
            $strategy->abandon($lockedGame, $player);
        });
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

    /**
     * Ensure the participant has not already finished or left this game.
     *
     * @throws CannotAbandonGameException
     */
    private function ensurePlayerActive(GamePlayer $player): void
    {
        if ($player->result !== null) {
            throw CannotAbandonGameException::playerAlreadyAbandoned();
        }
    }
}

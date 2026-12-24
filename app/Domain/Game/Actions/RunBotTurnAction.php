<?php

namespace App\Domain\Game\Actions;

use App\Domain\Game\Actions\Concerns\LocksGameAndPlayer;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Services\BotTurnService;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class RunBotTurnAction
{
    use LocksGameAndPlayer;

    public function __construct(
        private readonly BotTurnService $botTurnService,
    ) {}

    /**
     * Execute the active AI bot turn inside a transaction if it is currently the bot's turn.
     *
     * Returns true when a bot turn was executed, or false when skipped idempotently.
     *
     * @throws AuthorizationException
     */
    public function execute(Game $game, User $user): bool
    {
        return DB::transaction(function () use ($game, $user): bool {
            $lockedGame = $this->lockGame($game->id);
            $this->findAuthorizedPlayer($lockedGame, $user);

            if ($lockedGame->mode !== GameMode::Ai || $lockedGame->status !== GameStatus::InProgress) {
                return false;
            }

            $activePlayer = $lockedGame->players()
                ->where('seat', $lockedGame->current_seat)
                ->first();

            if (! $activePlayer instanceof GamePlayer || ! $activePlayer->is_ai || $activePlayer->result !== null) {
                return false;
            }

            $this->botTurnService->playTurn($lockedGame, $activePlayer);

            return true;
        });
    }
}

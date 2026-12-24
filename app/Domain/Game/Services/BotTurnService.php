<?php

namespace App\Domain\Game\Services;

use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Exceptions\CannotAdvancePhaseException;
use App\Domain\Game\Phases\RollPhaseHandler;
use App\Domain\Game\Phases\TradePhaseHandler;
use App\Models\Game;
use App\Models\GamePlayer;

class BotTurnService
{
    public function __construct(
        private readonly TradePhaseHandler $tradePhaseHandler,
        private readonly RollPhaseHandler $rollPhaseHandler,
    ) {}

    /**
     * Execute a full turn for the given AI bot player (MVP Easy: skip trade and roll dice).
     *
     * @throws CannotAdvancePhaseException
     */
    public function playTurn(Game $game, GamePlayer $botPlayer): void
    {
        if (! $botPlayer->is_ai) {
            throw CannotAdvancePhaseException::notPlayerTurn();
        }

        if ($game->status !== GameStatus::InProgress) {
            throw CannotAdvancePhaseException::forStatus($game->status);
        }

        if ($botPlayer->result !== null) {
            throw CannotAdvancePhaseException::playerAlreadyFinished();
        }

        if ($game->current_seat !== $botPlayer->seat) {
            throw CannotAdvancePhaseException::notPlayerTurn();
        }

        if ($game->phase === TurnPhase::Trade) {
            $this->tradePhaseHandler->handle($game, $botPlayer, ['skip' => true]);
            $game->refresh();
        }

        if ($game->status === GameStatus::InProgress
            && $game->phase === TurnPhase::Roll
            && $game->current_seat === $botPlayer->seat) {
            $this->rollPhaseHandler->handle($game, $botPlayer);
        }
    }
}

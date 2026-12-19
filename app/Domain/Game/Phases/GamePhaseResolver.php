<?php

namespace App\Domain\Game\Phases;

use App\Domain\Game\Enums\TurnPhase;

class GamePhaseResolver
{
    public function __construct(
        private readonly TradePhaseHandler $tradePhaseHandler,
        private readonly RollPhaseHandler $rollPhaseHandler,
    ) {}

    /**
     * Resolve the handler responsible for the given turn phase.
     */
    public function resolve(TurnPhase $phase): GamePhaseHandler
    {
        return match ($phase) {
            TurnPhase::Trade => $this->tradePhaseHandler,
            TurnPhase::Roll => $this->rollPhaseHandler,
        };
    }
}

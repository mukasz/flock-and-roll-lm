<?php

namespace App\Domain\Game\Phases;

use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Exceptions\InvalidTradeException;
use App\Domain\Game\Services\TradeService;
use App\Domain\Game\Strategies\GameModeStrategyResolver;
use App\Models\Game;
use App\Models\GamePlayer;

class TradePhaseHandler implements GamePhaseHandler
{
    public function __construct(
        private readonly GameModeStrategyResolver $strategyResolver,
        private readonly TradeService $tradeService,
    ) {}

    /**
     * Execute a bank trade or skip the trade phase and advance to the roll phase.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handle(Game $game, GamePlayer $player, array $payload = []): void
    {
        $hasGive = array_key_exists('give', $payload);
        $hasReceive = array_key_exists('receive', $payload);

        if ($payload === [] || (($payload['skip'] ?? false) === true && ! $hasGive && ! $hasReceive)) {
            $this->tradeService->skip($game, $player);

            return;
        }

        $give = $payload['give'] ?? [];
        $receive = $payload['receive'] ?? [];

        if (! is_array($give) || ! is_array($receive)) {
            throw InvalidTradeException::invalidPayload();
        }

        $this->tradeService->trade($game, $player, $give, $receive, advancePhase: false);

        $game->refresh();

        if ($this->strategyResolver->resolve($game->mode)->resolveVictory($game, $player)) {
            return;
        }

        $game->update([
            'phase' => TurnPhase::Roll,
        ]);
    }
}

<?php

namespace App\Domain\Game\Actions;

use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Strategies\GameModeStrategy;
use App\Domain\Game\Strategies\GameModeStrategyResolver;
use App\Models\Game;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateGameAction
{
    private const int MAX_CODE_ATTEMPTS = 5;

    public function __construct(
        private readonly GameModeStrategyResolver $strategyResolver,
    ) {}

    /**
     * Create a new game for the given user and mode inside a transaction.
     */
    public function execute(User $user, GameMode $mode = GameMode::Single): Game
    {
        $strategy = $this->strategyResolver->resolve($mode);

        for ($attempt = 1; $attempt <= self::MAX_CODE_ATTEMPTS; $attempt++) {
            try {
                return DB::transaction(fn (): Game => $this->createGameWithPlayers($user, $strategy));
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === self::MAX_CODE_ATTEMPTS) {
                    throw $exception;
                }
            }
        }

        throw new \RuntimeException('Failed to generate a unique game code.');
    }

    /**
     * Persist the game record and its initial players using the resolved strategy.
     */
    private function createGameWithPlayers(User $user, GameModeStrategy $strategy): Game
    {
        $game = Game::query()->create([
            'code' => $this->generateCode(),
            'mode' => $strategy->mode(),
            'status' => $strategy->initialStatus(),
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
            'current_seat' => 1,
            'state' => $strategy->initialState(),
        ]);

        $strategy->createPlayers($game, $user);

        return $game;
    }

    /**
     * Generate a 6-character alphanumeric game code.
     */
    private function generateCode(): string
    {
        return Str::upper(Str::random(6));
    }
}

<?php

namespace App\Domain\Game\Strategies;

use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Exceptions\UnsupportedGameModeException;

class GameModeStrategyResolver
{
    /**
     * Registered strategies indexed by GameMode value.
     *
     * @var array<string, GameModeStrategy>
     */
    private array $strategies = [];

    public function __construct(
        SinglePlayerStrategy $singlePlayerStrategy,
        PvpGameStrategy $pvpGameStrategy,
        AiGameStrategy $aiGameStrategy,
    ) {
        $this->register($singlePlayerStrategy);
        $this->register($pvpGameStrategy);
        $this->register($aiGameStrategy);
    }

    /**
     * Resolve the strategy for the given game mode or throw if unsupported.
     *
     * @throws UnsupportedGameModeException
     */
    public function resolve(GameMode $mode): GameModeStrategy
    {
        return $this->strategies[$mode->value]
            ?? throw UnsupportedGameModeException::forMode($mode);
    }

    /**
     * Register a game mode strategy.
     */
    private function register(GameModeStrategy $strategy): void
    {
        $this->strategies[$strategy->mode()->value] = $strategy;
    }
}

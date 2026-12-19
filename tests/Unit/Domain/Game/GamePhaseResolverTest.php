<?php

namespace Tests\Unit\Domain\Game;

use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Phases\GamePhaseResolver;
use App\Domain\Game\Phases\RollPhaseHandler;
use App\Domain\Game\Phases\TradePhaseHandler;
use App\Domain\Game\Strategies\SinglePlayerStrategy;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GamePhaseResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_resolver_returns_trade_phase_handler_for_trade_phase(): void
    {
        $resolver = app(GamePhaseResolver::class);

        $this->assertInstanceOf(TradePhaseHandler::class, $resolver->resolve(TurnPhase::Trade));
    }

    public function test_resolver_returns_roll_phase_handler_for_roll_phase(): void
    {
        $resolver = app(GamePhaseResolver::class);

        $this->assertInstanceOf(RollPhaseHandler::class, $resolver->resolve(TurnPhase::Roll));
    }

    public function test_single_player_end_turn_increments_turn_count_and_resets_phase_to_trade(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Roll,
            'turn_count' => 3,
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
        ]);

        $strategy = new SinglePlayerStrategy;
        $strategy->endTurn($game, $player);

        $game->refresh();
        $this->assertSame(4, $game->turn_count);
        $this->assertSame(TurnPhase::Trade, $game->phase);
    }
}

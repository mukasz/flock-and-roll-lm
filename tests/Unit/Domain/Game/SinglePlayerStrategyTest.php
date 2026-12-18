<?php

namespace Tests\Unit\Domain\Game;

use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Exceptions\UnsupportedGameModeException;
use App\Domain\Game\Strategies\GameModeStrategyResolver;
use App\Domain\Game\Strategies\SinglePlayerStrategy;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SinglePlayerStrategyTest extends TestCase
{
    use RefreshDatabase;

    public function test_abandon_marks_single_player_game_as_abandoned_and_player_as_loss(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        $strategy = new SinglePlayerStrategy();
        $strategy->abandon($game, $player);

        $this->assertSame(GameStatus::Abandoned, $game->fresh()->status);
        $this->assertSame(GameResult::Loss, $player->fresh()->result);
    }

    public function test_resolver_returns_single_player_strategy_and_throws_for_unsupported_modes(): void
    {
        $resolver = app(GameModeStrategyResolver::class);

        $this->assertInstanceOf(SinglePlayerStrategy::class, $resolver->resolve(GameMode::Single));

        $this->expectException(UnsupportedGameModeException::class);
        $resolver->resolve(GameMode::Ai);
    }

    public function test_resolver_throws_for_pvp_mode(): void
    {
        $resolver = app(GameModeStrategyResolver::class);

        $this->expectException(UnsupportedGameModeException::class);
        $resolver->resolve(GameMode::Pvp);
    }
}

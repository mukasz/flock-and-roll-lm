<?php

namespace Tests\Unit\Domain\Game;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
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

        $strategy = new SinglePlayerStrategy;
        $strategy->abandon($game, $player);

        $this->assertSame(GameStatus::Abandoned, $game->fresh()->status);
        $this->assertSame(GameResult::Loss, $player->fresh()->result);
    }

    public function test_resolve_victory_marks_game_finished_player_win_and_logs_event(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Sheep, 1);
        $state->transferFromBank(1, Animal::Pig, 1);
        $state->transferFromBank(1, Animal::Cow, 1);
        $state->transferFromBank(1, Animal::Horse, 1);

        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 7,
            'state' => $state->toArray(),
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        $strategy = new SinglePlayerStrategy;
        $won = $strategy->resolveVictory($game, $player);

        $freshGame = $game->fresh();
        $freshPlayer = $player->fresh();
        $updatedState = GameState::fromArray($freshGame->state ?? []);

        $this->assertTrue($won);
        $this->assertSame(GameStatus::Finished, $freshGame->status);
        $this->assertSame(TurnPhase::Trade, $freshGame->phase);
        $this->assertSame(7, $freshGame->turn_count);
        $this->assertSame(GameResult::Win, $freshPlayer->result);
        $this->assertCount(1, $updatedState->log());
        $this->assertSame('win', $updatedState->log()[0]['type']);
        $this->assertSame(7, $updatedState->log()[0]['turn']);
        $this->assertSame(1, $updatedState->log()[0]['seat']);
    }

    public function test_resolve_victory_returns_false_and_does_not_mutate_state_when_herd_incomplete(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Sheep, 1);
        $state->transferFromBank(1, Animal::Pig, 1);
        $state->transferFromBank(1, Animal::Cow, 1);
        $state->transferFromBank(1, Animal::SmallDog, 1);
        $state->transferFromBank(1, Animal::BigDog, 1);

        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Roll,
            'turn_count' => 4,
            'state' => $state->toArray(),
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        $strategy = new SinglePlayerStrategy;
        $won = $strategy->resolveVictory($game, $player);

        $freshGame = $game->fresh();
        $freshPlayer = $player->fresh();

        $this->assertFalse($won);
        $this->assertSame(GameStatus::InProgress, $freshGame->status);
        $this->assertSame(TurnPhase::Roll, $freshGame->phase);
        $this->assertSame(4, $freshGame->turn_count);
        $this->assertNull($freshPlayer->result);
        $this->assertEquals($state->toArray(), $freshGame->state);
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

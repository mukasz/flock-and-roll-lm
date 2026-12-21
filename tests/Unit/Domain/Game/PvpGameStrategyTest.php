<?php

namespace Tests\Unit\Domain\Game;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Exceptions\CannotAdvancePhaseException;
use App\Domain\Game\Strategies\PvpGameStrategy;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PvpGameStrategyTest extends TestCase
{
    use RefreshDatabase;

    public function test_pvp_strategy_returns_expected_mode_status_and_initial_state(): void
    {
        $strategy = new PvpGameStrategy;

        $this->assertSame(GameMode::Pvp, $strategy->mode());
        $this->assertSame(GameStatus::Waiting, $strategy->initialStatus());

        $stateArray = $strategy->initialState();
        $this->assertEquals(GameState::initial([1])->toArray(), $stateArray);

        $state = GameState::fromArray($stateArray);
        $this->assertSame(Animal::Rabbit->bankLimit() - 1, $state->bankCount(Animal::Rabbit));
        $this->assertSame(1, $state->herdCount(1, Animal::Rabbit));
    }

    public function test_pvp_strategy_creates_host_at_seat_one(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::Waiting,
        ]);

        (new PvpGameStrategy)->createPlayers($game, $user);

        $player = GamePlayer::query()->where('game_id', $game->id)->first();

        $this->assertNotNull($player);
        $this->assertSame($user->id, $player->user_id);
        $this->assertSame(1, $player->seat);
        $this->assertFalse($player->is_ai);
        $this->assertNull($player->result);
    }

    public function test_pvp_strategy_abandon_marks_game_abandoned_and_player_loss(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::Waiting,
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        (new PvpGameStrategy)->abandon($game, $player);

        $freshGame = $game->fresh();
        $log = GameState::fromArray($freshGame->state ?? [])->log();

        $this->assertSame(GameStatus::Abandoned, $freshGame->status);
        $this->assertSame(GameResult::Loss, $player->fresh()->result);
        $this->assertCount(1, $log);
        $this->assertSame('abandon', $log[0]['type']);
        $this->assertSame(1, $log[0]['seat']);
    }

    public function test_pvp_strategy_abandon_by_non_host_in_waiting_room_keeps_game_waiting(): void
    {
        $host = User::factory()->create();
        $guest = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::Waiting,
            'state' => GameState::initial([1, 2])->toArray(),
        ]);
        $hostPlayer = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $host->id,
            'seat' => 1,
            'result' => null,
        ]);
        $guestPlayer = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $guest->id,
            'seat' => 2,
            'result' => null,
        ]);

        (new PvpGameStrategy)->abandon($game, $guestPlayer);

        $freshGame = $game->fresh();
        $state = GameState::fromArray($freshGame->state ?? []);
        $log = $state->log();

        $this->assertSame(GameStatus::Waiting, $freshGame->status);
        $this->assertNull($hostPlayer->fresh()->result);
        $this->assertDatabaseMissing('game_players', ['id' => $guestPlayer->id]);
        $this->assertFalse($state->hasSeat(2));
        $this->assertSame(59, $state->bankCount(Animal::Rabbit));
        $this->assertCount(1, $log);
        $this->assertSame('abandon', $log[0]['type']);
        $this->assertSame(2, $log[0]['seat']);
    }

    public function test_pvp_strategy_resolve_victory_returns_false(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::Waiting,
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        $this->assertFalse((new PvpGameStrategy)->resolveVictory($game, $player));
        $this->assertSame(GameStatus::Waiting, $game->fresh()->status);
        $this->assertNull($player->fresh()->result);
    }

    public function test_pvp_strategy_end_turn_throws_exception_for_waiting_game(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::Waiting,
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        $this->expectException(CannotAdvancePhaseException::class);

        (new PvpGameStrategy)->endTurn($game, $player);
    }
}

<?php

namespace Tests\Unit\Domain\Game;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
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

    public function test_pvp_strategy_resolve_victory_returns_false_without_winning_herd(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'state' => GameState::initial([1])->toArray(),
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        $this->assertFalse((new PvpGameStrategy)->resolveVictory($game, $player));
        $this->assertSame(GameStatus::InProgress, $game->fresh()->status);
        $this->assertNull($player->fresh()->result);
    }

    public function test_pvp_strategy_resolve_victory_returns_false_for_non_in_progress_game(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Sheep, 1);
        $state->transferFromBank(1, Animal::Pig, 1);
        $state->transferFromBank(1, Animal::Cow, 1);
        $state->transferFromBank(1, Animal::Horse, 1);

        foreach ([GameStatus::Waiting, GameStatus::Finished, GameStatus::Abandoned] as $status) {
            $game = Game::factory()->create([
                'mode' => GameMode::Pvp,
                'status' => $status,
                'state' => $state->toArray(),
            ]);
            $player = GamePlayer::factory()->create([
                'game_id' => $game->id,
                'seat' => 1,
                'result' => null,
            ]);

            $this->assertFalse((new PvpGameStrategy)->resolveVictory($game, $player));
            $this->assertSame($status, $game->fresh()->status);
            $this->assertNull($player->fresh()->result);
        }
    }

    public function test_pvp_strategy_resolve_victory_finishes_game_with_win_and_losses_for_other_active_players(): void
    {
        $state = GameState::initial([1, 2, 3]);
        $state->transferFromBank(1, Animal::Sheep, 1);
        $state->transferFromBank(1, Animal::Pig, 1);
        $state->transferFromBank(1, Animal::Cow, 1);
        $state->transferFromBank(1, Animal::Horse, 1);

        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'turn_count' => 4,
            'current_seat' => 1,
            'state' => $state->toArray(),
        ]);

        $winner = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'seat' => 1,
            'result' => null,
        ]);
        $activeOpponent = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'seat' => 2,
            'result' => null,
        ]);
        $alreadyFinishedOpponent = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'seat' => 3,
            'result' => GameResult::Draw,
        ]);

        $won = (new PvpGameStrategy)->resolveVictory($game, $winner);

        $this->assertTrue($won);

        $freshGame = $game->fresh();
        $log = GameState::fromArray($freshGame->state ?? [])->log();

        $this->assertSame(GameStatus::Finished, $freshGame->status);
        $this->assertSame(GameResult::Win, $winner->fresh()->result);
        $this->assertSame(GameResult::Loss, $activeOpponent->fresh()->result);
        $this->assertSame(GameResult::Draw, $alreadyFinishedOpponent->fresh()->result);
        $this->assertCount(1, $log);
        $this->assertSame('win', $log[0]['type']);
        $this->assertSame(1, $log[0]['seat']);
        $this->assertSame(4, $log[0]['turn']);
    }

    public function test_pvp_strategy_end_turn_cycles_through_three_active_players_and_increments_turn_after_full_round(): void
    {
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Roll,
            'turn_count' => 1,
            'current_seat' => 1,
            'state' => GameState::initial([1, 2, 3])->toArray(),
        ]);

        $player1 = GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 1, 'result' => null]);
        $player2 = GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 2, 'result' => null]);
        $player3 = GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 3, 'result' => null]);

        $strategy = new PvpGameStrategy;

        $strategy->endTurn($game, $player1);
        $game->refresh();
        $this->assertSame(2, $game->current_seat);
        $this->assertSame(1, $game->turn_count);
        $this->assertSame(TurnPhase::Trade, $game->phase);

        $game->update(['phase' => TurnPhase::Roll]);
        $strategy->endTurn($game, $player2);
        $game->refresh();
        $this->assertSame(3, $game->current_seat);
        $this->assertSame(1, $game->turn_count);
        $this->assertSame(TurnPhase::Trade, $game->phase);

        $game->update(['phase' => TurnPhase::Roll]);
        $strategy->endTurn($game, $player3);
        $game->refresh();
        $this->assertSame(1, $game->current_seat);
        $this->assertSame(2, $game->turn_count);
        $this->assertSame(TurnPhase::Trade, $game->phase);
    }

    public function test_pvp_strategy_end_turn_skips_inactive_players_with_result(): void
    {
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Roll,
            'turn_count' => 2,
            'current_seat' => 1,
            'state' => GameState::initial([1, 2, 3])->toArray(),
        ]);

        $player1 = GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 1, 'result' => null]);
        GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 2, 'result' => GameResult::Loss]);
        $player3 = GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 3, 'result' => null]);

        $strategy = new PvpGameStrategy;

        $strategy->endTurn($game, $player1);
        $game->refresh();
        $this->assertSame(3, $game->current_seat);
        $this->assertSame(2, $game->turn_count);

        $strategy->endTurn($game, $player3);
        $game->refresh();
        $this->assertSame(1, $game->current_seat);
        $this->assertSame(3, $game->turn_count);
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

    public function test_pvp_strategy_abandon_in_progress_three_player_game_returns_animals_to_bank_and_keeps_game_running(): void
    {
        $state = GameState::initial([1, 2, 3]);
        $state->transferFromBank(2, Animal::Horse, 1);
        $state->transferFromBank(2, Animal::SmallDog, 2);
        $state->transferFromBank(2, Animal::BigDog, 1);
        $state->transferFromBank(2, Animal::Sheep, 3);

        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Roll,
            'turn_count' => 3,
            'current_seat' => 1,
            'state' => $state->toArray(),
        ]);

        $player1 = GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 1, 'result' => null]);
        $player2 = GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 2, 'result' => null]);
        $player3 = GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 3, 'result' => null]);

        (new PvpGameStrategy)->abandon($game, $player2);

        $freshGame = $game->fresh();
        $freshState = GameState::fromArray($freshGame->state ?? []);
        $log = $freshState->log();

        $this->assertSame(GameStatus::InProgress, $freshGame->status);
        $this->assertSame(1, $freshGame->current_seat);
        $this->assertSame(3, $freshGame->turn_count);
        $this->assertSame(TurnPhase::Roll, $freshGame->phase);
        $this->assertSame(GameResult::Loss, $player2->fresh()->result);
        $this->assertNull($player1->fresh()->result);
        $this->assertNull($player3->fresh()->result);
        $this->assertFalse($freshState->hasSeat(2));
        $this->assertSame(Animal::Horse->bankLimit(), $freshState->bankCount(Animal::Horse));
        $this->assertSame(Animal::SmallDog->bankLimit(), $freshState->bankCount(Animal::SmallDog));
        $this->assertSame(Animal::BigDog->bankLimit(), $freshState->bankCount(Animal::BigDog));
        $this->assertSame(Animal::Sheep->bankLimit(), $freshState->bankCount(Animal::Sheep));
        $this->assertSame(Animal::Rabbit->bankLimit() - 2, $freshState->bankCount(Animal::Rabbit));
        $this->assertCount(1, $log);
        $this->assertSame('abandon', $log[0]['type']);
        $this->assertSame(2, $log[0]['seat']);
    }

    public function test_pvp_strategy_abandon_in_progress_advances_turn_when_current_player_leaves(): void
    {
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Roll,
            'turn_count' => 2,
            'current_seat' => 2,
            'state' => GameState::initial([1, 2, 3, 4])->toArray(),
        ]);

        GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 1, 'result' => null]);
        $player2 = GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 2, 'result' => null]);
        GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 3, 'result' => null]);
        GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 4, 'result' => null]);

        (new PvpGameStrategy)->abandon($game, $player2);

        $freshGame = $game->fresh();

        $this->assertSame(GameStatus::InProgress, $freshGame->status);
        $this->assertSame(3, $freshGame->current_seat);
        $this->assertSame(TurnPhase::Trade, $freshGame->phase);
        $this->assertSame(2, $freshGame->turn_count);
    }

    public function test_pvp_strategy_abandon_in_progress_wraps_turn_and_increments_turn_count_when_last_seat_leaves(): void
    {
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Roll,
            'turn_count' => 2,
            'current_seat' => 3,
            'state' => GameState::initial([1, 2, 3])->toArray(),
        ]);

        GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 1, 'result' => null]);
        GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 2, 'result' => null]);
        $player3 = GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 3, 'result' => null]);

        (new PvpGameStrategy)->abandon($game, $player3);

        $freshGame = $game->fresh();

        $this->assertSame(GameStatus::InProgress, $freshGame->status);
        $this->assertSame(1, $freshGame->current_seat);
        $this->assertSame(TurnPhase::Trade, $freshGame->phase);
        $this->assertSame(3, $freshGame->turn_count);
    }

    public function test_pvp_strategy_abandon_in_progress_finishes_game_with_win_when_one_active_player_remains(): void
    {
        $state = GameState::initial([1, 2]);
        $state->transferFromBank(2, Animal::Horse, 1);
        $state->transferFromBank(2, Animal::BigDog, 1);

        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 4,
            'current_seat' => 2,
            'state' => $state->toArray(),
        ]);

        $player1 = GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 1, 'result' => null]);
        $player2 = GamePlayer::factory()->create(['game_id' => $game->id, 'seat' => 2, 'result' => null]);

        (new PvpGameStrategy)->abandon($game, $player2);

        $freshGame = $game->fresh();
        $freshState = GameState::fromArray($freshGame->state ?? []);
        $log = $freshState->log();

        $this->assertSame(GameStatus::Finished, $freshGame->status);
        $this->assertSame(GameResult::Loss, $player2->fresh()->result);
        $this->assertSame(GameResult::Win, $player1->fresh()->result);
        $this->assertFalse($freshState->hasSeat(2));
        $this->assertSame(Animal::Horse->bankLimit(), $freshState->bankCount(Animal::Horse));
        $this->assertSame(Animal::BigDog->bankLimit(), $freshState->bankCount(Animal::BigDog));
        $this->assertCount(2, $log);
        $this->assertSame('abandon', $log[0]['type']);
        $this->assertSame(2, $log[0]['seat']);
        $this->assertSame('win', $log[1]['type']);
        $this->assertSame(1, $log[1]['seat']);
    }
}

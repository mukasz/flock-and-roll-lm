<?php

namespace Tests\Feature\Game;

use App\Domain\Game\Contracts\DiceRoller;
use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\DieFace;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PvpTurnLoopTest extends TestCase
{
    use RefreshDatabase;

    public function test_three_player_pvp_turn_loop_advances_cyclically_and_increments_turn_count(): void
    {
        $this->bindDiceRoller(DieFace::Rabbit, DieFace::Sheep);

        [$game, $players] = $this->createInProgressPvpGame(3);

        // Seat 1: skip trade + roll -> Seat 2, turn 1
        $this->actingAs($players[0])->post(route('games.action', $game), ['skip' => true]);
        $this->assertSame(TurnPhase::Roll, $game->fresh()->phase);
        $this->actingAs($players[0])->post(route('games.action', $game));

        $game->refresh();
        $this->assertSame(2, $game->current_seat);
        $this->assertSame(1, $game->turn_count);
        $this->assertSame(TurnPhase::Trade, $game->phase);

        // Seat 2: skip trade + roll -> Seat 3, turn 1
        $this->actingAs($players[1])->post(route('games.action', $game), ['skip' => true]);
        $this->actingAs($players[1])->post(route('games.action', $game));

        $game->refresh();
        $this->assertSame(3, $game->current_seat);
        $this->assertSame(1, $game->turn_count);
        $this->assertSame(TurnPhase::Trade, $game->phase);

        // Seat 3: skip trade + roll -> Seat 1, turn 2
        $this->actingAs($players[2])->post(route('games.action', $game), ['skip' => true]);
        $this->actingAs($players[2])->post(route('games.action', $game));

        $game->refresh();
        $this->assertSame(1, $game->current_seat);
        $this->assertSame(2, $game->turn_count);
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertSame(GameStatus::InProgress, $game->status);
    }

    public function test_player_cannot_trade_or_roll_out_of_turn(): void
    {
        [$game, $players] = $this->createInProgressPvpGame(2);
        $initialState = $game->state;

        // Trade attempt out of turn
        $this->actingAs($players[1])
            ->post(route('games.action', $game), ['skip' => true])
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error');

        $game->refresh();
        $this->assertSame(1, $game->current_seat);
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertSame(1, $game->turn_count);
        $this->assertEquals($initialState, $game->state);

        // Roll attempt out of turn
        $game->update(['phase' => TurnPhase::Roll]);
        $this->actingAs($players[1])
            ->post(route('games.action', $game))
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error');

        $game->refresh();
        $this->assertSame(1, $game->current_seat);
        $this->assertSame(TurnPhase::Roll, $game->phase);
        $this->assertSame(1, $game->turn_count);
    }

    public function test_polling_is_disabled_on_players_own_turn_and_enabled_when_waiting_for_others(): void
    {
        [$game, $players] = $this->createInProgressPvpGame(2);

        // Active player (seat 1): NO wire:poll, sees turn action panel
        $this->actingAs($players[0])
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertDontSee('wire:poll.2s.visible', false)
            ->assertSee('data-test="turn-action-panel"', false)
            ->assertSee('data-test="skip-trade-button"', false)
            ->assertDontSee('data-test="waiting-for-turn-panel"', false);

        // Waiting player (seat 2): wire:poll enabled, action buttons hidden
        $this->actingAs($players[1])
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('wire:poll.2s.visible', false)
            ->assertSee('data-test="waiting-for-turn-panel"', false)
            ->assertDontSee('data-test="turn-action-panel"', false)
            ->assertDontSee('data-test="skip-trade-button"', false)
            ->assertDontSee('data-test="roll-dice-button"', false)
            ->assertDontSee('data-test="confirm-trade-button"', false);

        // Finished game: NO wire:poll for anyone
        $game->update(['status' => GameStatus::Finished]);

        $this->actingAs($players[0])
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertDontSee('wire:poll.2s.visible', false);

        $this->actingAs($players[1])
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertDontSee('wire:poll.2s.visible', false);
    }

    public function test_pvp_game_finishes_with_win_and_loss_when_player_completes_herd_via_trade(): void
    {
        $state = GameState::initial([1, 2, 3]);
        $state->transferFromBank(1, Animal::Rabbit, 6);
        $state->transferFromBank(1, Animal::Pig, 1);
        $state->transferFromBank(1, Animal::Cow, 1);
        $state->transferFromBank(1, Animal::Horse, 1);

        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 5,
            'current_seat' => 1,
            'state' => $state->toArray(),
        ]);

        $users = User::factory()->count(3)->create()->all();
        $gamePlayers = [];

        foreach ($users as $index => $user) {
            $gamePlayers[] = GamePlayer::factory()->create([
                'game_id' => $game->id,
                'user_id' => $user->id,
                'seat' => $index + 1,
                'is_ai' => false,
                'result' => null,
            ]);
        }

        $this->actingAs($users[0])
            ->post(route('games.action', $game), [
                'give' => [Animal::Rabbit->value => 6],
                'receive' => [Animal::Sheep->value => 1],
            ])
            ->assertRedirect(route('games.show', $game))
            ->assertSessionMissing('error');

        $this->assertSame(GameStatus::Finished, $game->fresh()->status);
        $this->assertSame(GameResult::Win, $gamePlayers[0]->fresh()->result);
        $this->assertSame(GameResult::Loss, $gamePlayers[1]->fresh()->result);
        $this->assertSame(GameResult::Loss, $gamePlayers[2]->fresh()->result);
    }

    /**
     * @return array{0: Game, 1: list<User>}
     */
    private function createInProgressPvpGame(int $playerCount): array
    {
        $users = User::factory()->count($playerCount)->create()->values()->all();
        $seats = range(1, $playerCount);

        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
            'current_seat' => 1,
            'state' => GameState::initial($seats)->toArray(),
        ]);

        foreach ($users as $index => $user) {
            GamePlayer::factory()->create([
                'game_id' => $game->id,
                'user_id' => $user->id,
                'seat' => $index + 1,
                'is_ai' => false,
                'result' => null,
            ]);
        }

        return [$game, $users];
    }

    private function bindDiceRoller(DieFace $green, DieFace $red): void
    {
        $this->app->instance(DiceRoller::class, new class($green, $red) implements DiceRoller
        {
            public function __construct(
                private readonly DieFace $green,
                private readonly DieFace $red,
            ) {}

            public function roll(): array
            {
                return [
                    'green' => $this->green,
                    'red' => $this->red,
                ];
            }
        });
    }
}

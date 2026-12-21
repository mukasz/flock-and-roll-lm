<?php

namespace Tests\Feature\Game;

use App\Domain\Game\Actions\AdvancePhaseAction;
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

class TurnLoopTest extends TestCase
{
    use RefreshDatabase;

    public function test_single_player_completes_full_turn_loop_and_advances_turn_count(): void
    {
        $this->app->instance(DiceRoller::class, new class implements DiceRoller
        {
            public function roll(): array
            {
                return [
                    'green' => DieFace::Rabbit,
                    'red' => DieFace::Sheep,
                ];
            }
        });

        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
            'current_seat' => 1,
            'state' => GameState::initial([1])->toArray(),
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        // Phase 1: Confirm trade (extra payload should be ignored)
        $this->actingAs($user)
            ->post(route('games.action', $game), ['give' => 'rabbit', 'take' => 'sheep'])
            ->assertRedirect(route('games.show', $game));

        $game->refresh();
        $this->assertSame(TurnPhase::Roll, $game->phase);
        $this->assertSame(1, $game->turn_count);
        $this->assertNull($game->state['last_roll'] ?? null);

        // Phase 2: Roll dice -> breeds rabbit (1 -> 2), records log, advances to turn 2, trade phase
        $this->actingAs($user)
            ->post(route('games.action', $game))
            ->assertRedirect(route('games.show', $game));

        $game->refresh();
        $state = GameState::fromArray($game->state ?? []);
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertSame(2, $game->turn_count);
        $this->assertEquals([
            'green' => 'rabbit',
            'red' => 'sheep',
            'seat' => 1,
            'turn' => 1,
        ], $state->lastRoll());
        $this->assertSame(2, $state->herdCount(1, Animal::Rabbit));
        $this->assertSame(58, $state->bankCount(Animal::Rabbit));
        $this->assertCount(2, $state->log());
        $this->assertSame('trade_skip', $state->log()[0]['type']);
        $this->assertSame('roll', $state->log()[1]['type']);
        $this->assertSame(['rabbit' => 1], $state->log()[1]['gains']);
    }

    public function test_advance_phase_executes_valid_trade_payload_and_advances_to_roll(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Rabbit, 5);

        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
            'current_seat' => 1,
            'state' => $state->toArray(),
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        app(AdvancePhaseAction::class)->execute($game, $user, [
            'give' => ['rabbit' => 6],
            'receive' => ['sheep' => 1],
        ]);

        $game->refresh();
        $updatedState = GameState::fromArray($game->state ?? []);

        $this->assertSame(TurnPhase::Roll, $game->phase);
        $this->assertSame(0, $updatedState->herdCount(1, Animal::Rabbit));
        $this->assertSame(1, $updatedState->herdCount(1, Animal::Sheep));
        $this->assertSame(60, $updatedState->bankCount(Animal::Rabbit));
        $this->assertSame(23, $updatedState->bankCount(Animal::Sheep));
        $this->assertCount(1, $updatedState->log());
        $this->assertSame('trade', $updatedState->log()[0]['type']);
    }

    public function test_non_participant_is_forbidden_from_advancing_phase(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
            'current_seat' => 1,
            'state' => ['last_roll' => null],
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $owner->id,
            'seat' => 1,
        ]);

        $this->actingAs($stranger)
            ->post(route('games.action', $game))
            ->assertForbidden();

        $game->refresh();
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertSame(1, $game->turn_count);
        $this->assertNull($game->state['last_roll'] ?? null);
    }

    public function test_guest_is_redirected_to_login_when_advancing_phase(): void
    {
        $owner = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $owner->id,
            'seat' => 1,
        ]);

        $this->post(route('games.action', $game))
            ->assertRedirect(route('login'));
    }

    public function test_cannot_advance_phase_for_finished_abandoned_or_waiting_game(): void
    {
        foreach ([GameStatus::Finished, GameStatus::Abandoned, GameStatus::Waiting] as $status) {
            $user = User::factory()->create();
            $game = Game::factory()->create([
                'mode' => GameMode::Single,
                'status' => $status,
                'phase' => TurnPhase::Trade,
                'turn_count' => 1,
                'current_seat' => 1,
                'state' => ['last_roll' => null],
            ]);
            GamePlayer::factory()->create([
                'game_id' => $game->id,
                'user_id' => $user->id,
                'seat' => 1,
            ]);

            $this->actingAs($user)
                ->post(route('games.action', $game))
                ->assertRedirect(route('games.show', $game))
                ->assertSessionHas('error');

            $game->refresh();
            $this->assertSame(TurnPhase::Trade, $game->phase);
            $this->assertSame(1, $game->turn_count);
            $this->assertNull($game->state['last_roll'] ?? null);
        }
    }

    public function test_cannot_advance_phase_when_it_is_not_players_turn(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
            'current_seat' => 2,
            'state' => ['last_roll' => null],
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
        ]);

        $this->actingAs($user)
            ->post(route('games.action', $game))
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error');

        $game->refresh();
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertSame(1, $game->turn_count);
    }

    public function test_cannot_advance_phase_when_player_already_has_result(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
            'current_seat' => 1,
            'state' => ['last_roll' => null],
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => GameResult::Loss,
        ]);

        $this->actingAs($user)
            ->post(route('games.action', $game))
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error');

        $game->refresh();
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertSame(1, $game->turn_count);
    }

    public function test_board_renders_trade_button_in_trade_phase_and_roll_button_in_roll_phase(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
            'current_seat' => 1,
            'state' => ['last_roll' => null],
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('confirm-trade-button')
            ->assertSee('Zatwierdź wymianę')
            ->assertDontSee('roll-dice-button')
            ->assertDontSee('last-roll-panel');

        $game->update([
            'phase' => TurnPhase::Roll,
        ]);

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('roll-dice-button')
            ->assertSee('Rzuć kośćmi')
            ->assertDontSee('confirm-trade-button');

        $game->update([
            'phase' => TurnPhase::Trade,
            'turn_count' => 2,
            'state' => [
                'last_roll' => [
                    'green' => 'sheep',
                    'red' => 'pig',
                    'seat' => 1,
                    'turn' => 1,
                ],
            ],
        ]);

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('last-roll-panel')
            ->assertSee('Owca')
            ->assertSee('Świnia')
            ->assertSee('Tura 1 · Miejsce 1');

        $game->update([
            'state' => [
                'last_roll' => [
                    'green' => 'wolf',
                    'red' => 'fox',
                    'seat' => 1,
                    'turn' => 2,
                ],
            ],
        ]);

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('last-roll-panel')
            ->assertSee('Wilk')
            ->assertSee('Lis')
            ->assertSee('Tura 2 · Miejsce 1');
    }

    public function test_board_hides_turn_action_buttons_when_not_players_turn_or_inactive_game(): void
    {
        $inactiveCases = [
            [GameStatus::Finished, 1, null],
            [GameStatus::Abandoned, 1, null],
            [GameStatus::InProgress, 2, null],
            [GameStatus::InProgress, 1, GameResult::Loss],
        ];

        foreach ($inactiveCases as [$status, $currentSeat, $result]) {
            $user = User::factory()->create();
            $game = Game::factory()->create([
                'mode' => GameMode::Single,
                'status' => $status,
                'phase' => TurnPhase::Trade,
                'current_seat' => $currentSeat,
            ]);
            GamePlayer::factory()->create([
                'game_id' => $game->id,
                'user_id' => $user->id,
                'seat' => 1,
                'result' => $result,
            ]);

            $this->actingAs($user)
                ->get(route('games.show', $game))
                ->assertOk()
                ->assertDontSee('confirm-trade-button')
                ->assertDontSee('roll-dice-button');
        }
    }
}

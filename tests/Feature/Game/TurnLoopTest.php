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

        // Phase 1: Skip trade
        $this->actingAs($user)
            ->post(route('games.action', $game), ['skip' => 1])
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

    public function test_player_can_execute_upgrade_and_downgrade_trade_via_http(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Rabbit, 5);
        $state->transferFromBank(1, Animal::Cow, 1);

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

        // Upgrade: 6 rabbits -> 1 sheep (sent as HTML form strings)
        $this->actingAs($user)
            ->post(route('games.action', $game), [
                'give' => ['rabbit' => '6', 'sheep' => '0'],
                'receive' => ['sheep' => '1', 'pig' => ''],
            ])
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHasNoErrors();

        $game->refresh();
        $afterUpgrade = GameState::fromArray($game->state ?? []);
        $this->assertSame(TurnPhase::Roll, $game->phase);
        $this->assertSame(0, $afterUpgrade->herdCount(1, Animal::Rabbit));
        $this->assertSame(1, $afterUpgrade->herdCount(1, Animal::Sheep));
        $this->assertSame(60, $afterUpgrade->bankCount(Animal::Rabbit));
        $this->assertSame(23, $afterUpgrade->bankCount(Animal::Sheep));
        $this->assertCount(1, $afterUpgrade->log());
        $this->assertSame('trade', $afterUpgrade->log()[0]['type']);

        // Downgrade: 1 cow -> 3 pigs (single-step, sent as HTML form strings)
        $game->update(['phase' => TurnPhase::Trade, 'turn_count' => 2]);

        $this->actingAs($user)
            ->post(route('games.action', $game), [
                'give' => ['cow' => '1'],
                'receive' => ['pig' => '3'],
            ])
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHasNoErrors();

        $game->refresh();
        $afterDowngrade = GameState::fromArray($game->state ?? []);
        $this->assertSame(TurnPhase::Roll, $game->phase);
        $this->assertSame(0, $afterDowngrade->herdCount(1, Animal::Cow));
        $this->assertSame(3, $afterDowngrade->herdCount(1, Animal::Pig));
        $this->assertSame(1, $afterDowngrade->herdCount(1, Animal::Sheep));
        $this->assertSame(0, $afterDowngrade->herdCount(1, Animal::Rabbit));
        $this->assertSame(12, $afterDowngrade->bankCount(Animal::Cow));
        $this->assertSame(17, $afterDowngrade->bankCount(Animal::Pig));
        $this->assertSame(23, $afterDowngrade->bankCount(Animal::Sheep));
        $this->assertSame(60, $afterDowngrade->bankCount(Animal::Rabbit));
        $this->assertCount(2, $afterDowngrade->log());
        $this->assertSame('trade', $afterDowngrade->log()[1]['type']);
    }

    public function test_disallowed_downgrade_trade_is_rejected_via_http_without_mutating_state(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Cow, 2);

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

        $disallowedPayloads = [
            ['give' => ['cow' => '1'], 'receive' => ['pig' => '2', 'sheep' => '1', 'rabbit' => '6']],
            ['give' => ['cow' => '1'], 'receive' => ['sheep' => '6']],
            ['give' => ['cow' => '2'], 'receive' => ['pig' => '6']],
        ];

        foreach ($disallowedPayloads as $payload) {
            $this->actingAs($user)
                ->post(route('games.action', $game), $payload)
                ->assertRedirect(route('games.show', $game))
                ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'Rozmienienie w dół'));

            $game->refresh();
            $this->assertSame(TurnPhase::Trade, $game->phase);
            $this->assertEquals($state->toArray(), $game->state);
        }
    }

    public function test_player_can_skip_trade_via_http(): void
    {
        $initialState = GameState::initial([1]);

        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
            'current_seat' => 1,
            'state' => $initialState->toArray(),
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        $this->actingAs($user)
            ->post(route('games.action', $game), ['skip' => '1'])
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHasNoErrors();

        $game->refresh();
        $updatedState = GameState::fromArray($game->state ?? []);
        $this->assertSame(TurnPhase::Roll, $game->phase);
        $this->assertSame(1, $updatedState->herdCount(1, Animal::Rabbit));
        $this->assertSame(59, $updatedState->bankCount(Animal::Rabbit));
        $this->assertCount(1, $updatedState->log());
        $this->assertSame('trade_skip', $updatedState->log()[0]['type']);
    }

    public function test_invalid_trade_payload_is_rejected_with_validation_errors(): void
    {
        $initialState = GameState::initial([1]);

        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
            'current_seat' => 1,
            'state' => $initialState->toArray(),
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        $invalidPayloads = [
            ['give' => 'rabbit', 'receive' => ['sheep' => '1']],
            ['give' => ['rabbit' => '6'], 'receive' => 'sheep'],
            ['give' => ['dragon' => '1'], 'receive' => ['sheep' => '1']],
            ['give' => ['rabbit' => '6'], 'receive' => ['unicorn' => '1']],
            ['give' => ['rabbit' => '-1'], 'receive' => ['sheep' => '1']],
            ['give' => ['rabbit' => '1.5'], 'receive' => ['sheep' => '1']],
        ];

        foreach ($invalidPayloads as $payload) {
            $this->actingAs($user)
                ->postJson(route('games.action', $game), $payload)
                ->assertStatus(422);

            $this->actingAs($user)
                ->from(route('games.show', $game))
                ->post(route('games.action', $game), $payload)
                ->assertRedirect(route('games.show', $game))
                ->assertSessionHasErrors();
        }

        $game->refresh();
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertEquals($initialState->toArray(), $game->state);
    }

    public function test_domain_trade_errors_redirect_with_polish_flash_error(): void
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

        // Unbalanced trade
        $this->actingAs($user)
            ->post(route('games.action', $game), [
                'give' => ['rabbit' => '5'],
                'receive' => ['sheep' => '1'],
            ])
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'Nierówny bilans'));

        // Insufficient animals in player's herd
        $this->actingAs($user)
            ->post(route('games.action', $game), [
                'give' => ['sheep' => '1'],
                'receive' => ['rabbit' => '6'],
            ])
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'nie ma wystarczającej liczby zwierząt'));

        // Insufficient animals in bank (BigDog pool has only 2)
        $bankExhaustedState = GameState::initial([1]);
        $bankExhaustedState->transferFromBank(1, Animal::Horse, 2);
        $bankExhaustedState->transferFromBank(1, Animal::BigDog, 2);
        $game->update(['state' => $bankExhaustedState->toArray()]);

        $this->actingAs($user)
            ->post(route('games.action', $game), [
                'give' => ['horse' => '1'],
                'receive' => ['big_dog' => '2'],
            ])
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'Brak wystarczającej liczby zwierząt w banku'));

        $game->refresh();
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertEquals($bankExhaustedState->toArray(), $game->state);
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
            ->assertSee('trade-form')
            ->assertSee('confirm-trade-button')
            ->assertSee('skip-trade-button')
            ->assertSee('Zatwierdź wymianę')
            ->assertSee('Pomiń wymianę')
            ->assertDontSee('Wymiany z bankiem nie są jeszcze dostępne')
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
            ->assertDontSee('trade-form')
            ->assertDontSee('confirm-trade-button')
            ->assertDontSee('skip-trade-button');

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
                ->assertDontSee('trade-form')
                ->assertDontSee('confirm-trade-button')
                ->assertDontSee('skip-trade-button')
                ->assertDontSee('roll-dice-button');
        }
    }
}

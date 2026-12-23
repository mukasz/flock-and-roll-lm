<?php

namespace Tests\Feature\Game;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AbandonGameTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_single_player_participant_can_abandon_game_and_redirects_to_lobby(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        $response = $this->actingAs($user)
            ->post(route('games.abandon', $game));

        $response->assertRedirect(route('lobby'))
            ->assertSessionHas('status', 'Gra została opuszczona.');

        $game->refresh();
        $player->refresh();

        $this->assertSame(GameStatus::Abandoned, $game->status);
        $this->assertSame(GameResult::Loss, $player->result);
    }

    public function test_participant_can_abandon_waiting_game(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::Waiting,
            'phase' => TurnPhase::Trade,
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        $this->actingAs($user)
            ->post(route('games.abandon', $game))
            ->assertRedirect(route('lobby'));

        $this->assertSame(GameStatus::Abandoned, $game->fresh()->status);
        $this->assertSame(GameResult::Loss, $player->fresh()->result);
    }

    public function test_non_participant_is_forbidden_from_abandoning_game(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $owner->id,
            'seat' => 1,
            'result' => null,
        ]);

        $this->actingAs($stranger)
            ->post(route('games.abandon', $game))
            ->assertForbidden();

        $this->assertSame(GameStatus::InProgress, $game->fresh()->status);
        $this->assertNull($player->fresh()->result);
    }

    public function test_guest_is_redirected_to_login_when_attempting_to_abandon_game(): void
    {
        $owner = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $owner->id,
            'seat' => 1,
            'result' => null,
        ]);

        $this->post(route('games.abandon', $game))
            ->assertRedirect(route('login'));

        $this->assertSame(GameStatus::InProgress, $game->fresh()->status);
        $this->assertNull($player->fresh()->result);
    }

    public function test_cannot_abandon_finished_or_already_abandoned_game_without_overwriting_result(): void
    {
        $cases = [
            [GameStatus::Finished, GameResult::Win],
            [GameStatus::Abandoned, GameResult::Loss],
        ];

        foreach ($cases as [$initialStatus, $initialResult]) {
            $user = User::factory()->create();
            $game = Game::factory()->create([
                'mode' => GameMode::Single,
                'status' => $initialStatus,
            ]);
            $player = GamePlayer::factory()->create([
                'game_id' => $game->id,
                'user_id' => $user->id,
                'seat' => 1,
                'result' => $initialResult,
            ]);

            $this->actingAs($user)
                ->post(route('games.abandon', $game))
                ->assertRedirect(route('games.show', $game))
                ->assertSessionHas('error');

            $this->assertSame($initialStatus, $game->fresh()->status);
            $this->assertSame($initialResult, $player->fresh()->result);
        }
    }

    public function test_active_game_board_renders_abandon_button_and_confirmation_modal(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
        ]);

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('open-abandon-game-modal')
            ->assertSee('confirm-abandon-game-button')
            ->assertSee('wire:click="abandon"', escape: false);
    }

    public function test_finished_or_abandoned_game_board_hides_abandon_button(): void
    {
        foreach ([GameStatus::Finished, GameStatus::Abandoned] as $status) {
            $user = User::factory()->create();
            $game = Game::factory()->create([
                'mode' => GameMode::Single,
                'status' => $status,
            ]);
            GamePlayer::factory()->create([
                'game_id' => $game->id,
                'user_id' => $user->id,
                'seat' => 1,
            ]);

            $this->actingAs($user)
                ->get(route('games.show', $game))
                ->assertOk()
                ->assertDontSee('open-abandon-game-modal')
                ->assertDontSee('confirm-abandon-game-button');
        }
    }

    public function test_pvp_player_can_abandon_in_progress_three_player_game_and_animals_return_to_bank(): void
    {
        $state = GameState::initial([1, 2, 3]);
        $state->transferFromBank(2, Animal::Horse, 1);
        $state->transferFromBank(2, Animal::SmallDog, 1);

        $users = User::factory()->count(3)->create()->values()->all();
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 2,
            'current_seat' => 1,
            'state' => $state->toArray(),
        ]);

        $players = [];

        foreach ($users as $index => $user) {
            $players[] = GamePlayer::factory()->create([
                'game_id' => $game->id,
                'user_id' => $user->id,
                'seat' => $index + 1,
                'result' => null,
            ]);
        }

        $this->actingAs($users[1])
            ->post(route('games.abandon', $game))
            ->assertRedirect(route('lobby'))
            ->assertSessionHas('status', 'Gra została opuszczona.');

        $freshGame = $game->fresh();
        $freshState = GameState::fromArray($freshGame->state ?? []);

        $this->assertSame(GameStatus::InProgress, $freshGame->status);
        $this->assertSame(1, $freshGame->current_seat);
        $this->assertSame(GameResult::Loss, $players[1]->fresh()->result);
        $this->assertNull($players[0]->fresh()->result);
        $this->assertNull($players[2]->fresh()->result);
        $this->assertFalse($freshState->hasSeat(2));
        $this->assertSame(Animal::Horse->bankLimit(), $freshState->bankCount(Animal::Horse));
        $this->assertSame(Animal::SmallDog->bankLimit(), $freshState->bankCount(Animal::SmallDog));
        $this->assertSame(Animal::Rabbit->bankLimit() - 2, $freshState->bankCount(Animal::Rabbit));
    }

    public function test_pvp_current_player_leaving_passes_turn_to_next_active_player(): void
    {
        $users = User::factory()->count(3)->create()->values()->all();
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
            'current_seat' => 1,
            'state' => GameState::initial([1, 2, 3])->toArray(),
        ]);

        foreach ($users as $index => $user) {
            GamePlayer::factory()->create([
                'game_id' => $game->id,
                'user_id' => $user->id,
                'seat' => $index + 1,
                'result' => null,
            ]);
        }

        $this->actingAs($users[0])
            ->post(route('games.abandon', $game))
            ->assertRedirect(route('lobby'));

        $this->assertSame(GameStatus::InProgress, $game->fresh()->status);
        $this->assertSame(2, $game->fresh()->current_seat);
        $this->assertSame(TurnPhase::Trade, $game->fresh()->phase);

        // Seat 2 can immediately act in their new turn.
        $this->actingAs($users[1])
            ->post(route('games.action', $game), ['skip' => true])
            ->assertRedirect(route('games.show', $game))
            ->assertSessionMissing('error');

        $this->assertSame(TurnPhase::Roll, $game->fresh()->phase);
    }

    public function test_pvp_second_to_last_player_leaving_awards_win_to_remaining_player(): void
    {
        $users = User::factory()->count(3)->create()->values()->all();
        $state = GameState::initial([1, 2, 3]);
        $state->removeSeat(3);

        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 3,
            'current_seat' => 2,
            'state' => $state->toArray(),
        ]);

        $player1 = GamePlayer::factory()->create(['game_id' => $game->id, 'user_id' => $users[0]->id, 'seat' => 1, 'result' => null]);
        $player2 = GamePlayer::factory()->create(['game_id' => $game->id, 'user_id' => $users[1]->id, 'seat' => 2, 'result' => null]);
        GamePlayer::factory()->create(['game_id' => $game->id, 'user_id' => $users[2]->id, 'seat' => 3, 'result' => GameResult::Loss]);

        $this->actingAs($users[1])
            ->post(route('games.abandon', $game))
            ->assertRedirect(route('lobby'));

        $this->assertSame(GameStatus::Finished, $game->fresh()->status);
        $this->assertSame(GameResult::Win, $player1->fresh()->result);
        $this->assertSame(GameResult::Loss, $player2->fresh()->result);
    }

    public function test_pvp_player_who_already_abandoned_cannot_abandon_again(): void
    {
        $users = User::factory()->count(3)->create()->values()->all();
        $state = GameState::initial([1, 2, 3]);
        $state->removeSeat(2);

        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 2,
            'current_seat' => 1,
            'state' => $state->toArray(),
        ]);

        GamePlayer::factory()->create(['game_id' => $game->id, 'user_id' => $users[0]->id, 'seat' => 1, 'result' => null]);
        $abandonedPlayer = GamePlayer::factory()->create(['game_id' => $game->id, 'user_id' => $users[1]->id, 'seat' => 2, 'result' => GameResult::Loss]);
        GamePlayer::factory()->create(['game_id' => $game->id, 'user_id' => $users[2]->id, 'seat' => 3, 'result' => null]);

        $initialState = $game->state;

        $this->actingAs($users[1])
            ->post(route('games.abandon', $game))
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error');

        $this->assertSame(GameStatus::InProgress, $game->fresh()->status);
        $this->assertSame(GameResult::Loss, $abandonedPlayer->fresh()->result);
        $this->assertEquals($initialState, $game->fresh()->state);
    }

    public function test_pvp_in_progress_modal_mentions_returning_animals_to_bank(): void
    {
        $users = User::factory()->count(2)->create()->values()->all();
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'current_seat' => 1,
            'state' => GameState::initial([1, 2])->toArray(),
        ]);

        GamePlayer::factory()->create(['game_id' => $game->id, 'user_id' => $users[0]->id, 'seat' => 1, 'result' => null]);
        GamePlayer::factory()->create(['game_id' => $game->id, 'user_id' => $users[1]->id, 'seat' => 2, 'result' => GameResult::Loss]);

        $this->actingAs($users[0])
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('open-abandon-game-modal')
            ->assertSee('Wszystkie Twoje zwierzęta wrócą do banku');

        $this->actingAs($users[1])
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertDontSee('open-abandon-game-modal')
            ->assertDontSee('confirm-abandon-game-button');
    }

    public function test_single_player_modal_keeps_existing_abandon_message(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
        ]);

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('Gra zostanie zakończona jako porzucona')
            ->assertDontSee('Wszystkie Twoje zwierzęta wrócą do banku');
    }
}

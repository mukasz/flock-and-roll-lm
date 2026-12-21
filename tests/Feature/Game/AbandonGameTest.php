<?php

namespace Tests\Feature\Game;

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
}

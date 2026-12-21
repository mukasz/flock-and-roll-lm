<?php

namespace Tests\Feature\Game;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JoinGameTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login_when_visiting_join_link(): void
    {
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::Waiting,
            'state' => GameState::initial([1])->toArray(),
        ]);

        $this->get(route('games.join', ['code' => $game->code]))
            ->assertRedirect(route('login'));

        $this->assertSame(0, GamePlayer::query()->where('game_id', $game->id)->count());
    }

    public function test_players_two_through_five_can_join_pvp_waiting_room_via_link(): void
    {
        $host = User::factory()->create(['name' => 'Host Gracz']);
        $game = $this->createWaitingPvpRoom($host);

        $guests = User::factory()->count(4)->create();

        foreach ($guests as $index => $guest) {
            $expectedSeat = $index + 2;

            $this->actingAs($guest)
                ->get(route('games.join', ['code' => $game->code]))
                ->assertRedirect(route('games.show', $game));

            $player = GamePlayer::query()
                ->where('game_id', $game->id)
                ->where('user_id', $guest->id)
                ->first();

            $this->assertNotNull($player);
            $this->assertSame($expectedSeat, $player->seat);
            $this->assertFalse($player->is_ai);
            $this->assertNull($player->result);
        }

        $freshGame = $game->fresh();
        $state = GameState::fromArray($freshGame->state ?? []);

        $this->assertSame(5, GamePlayer::query()->where('game_id', $game->id)->count());
        $this->assertSame(Animal::Rabbit->bankLimit() - 5, $state->bankCount(Animal::Rabbit));

        for ($seat = 1; $seat <= 5; $seat++) {
            $this->assertTrue($state->hasSeat($seat));
            $this->assertSame(1, $state->herdCount($seat, Animal::Rabbit));
        }

        $log = $state->log();
        $this->assertCount(4, $log);

        foreach ($log as $index => $entry) {
            $this->assertSame('join', $entry['type']);
            $this->assertSame($index + 2, $entry['seat']);
        }
    }

    public function test_join_link_is_case_insensitive_for_game_code(): void
    {
        $host = User::factory()->create();
        $guest = User::factory()->create();
        $game = $this->createWaitingPvpRoom($host);

        $this->actingAs($guest)
            ->get(route('games.join', ['code' => strtolower($game->code)]))
            ->assertRedirect(route('games.show', $game));

        $this->assertSame(2, GamePlayer::query()->where('game_id', $game->id)->count());
    }

    public function test_sixth_player_is_rejected_with_polish_error_in_lobby(): void
    {
        $host = User::factory()->create();
        $game = $this->createWaitingPvpRoom($host);

        foreach (User::factory()->count(4)->create() as $guest) {
            $this->actingAs($guest)->get(route('games.join', ['code' => $game->code]));
        }

        $sixthPlayer = User::factory()->create();

        $this->actingAs($sixthPlayer)
            ->followingRedirects()
            ->get(route('games.join', ['code' => $game->code]))
            ->assertOk()
            ->assertSee('data-test="lobby-error-alert"', false)
            ->assertSee('Pokój jest pełny (maksymalnie 5 graczy).');

        $freshGame = $game->fresh();
        $state = GameState::fromArray($freshGame->state ?? []);

        $this->assertSame(5, GamePlayer::query()->where('game_id', $game->id)->count());
        $this->assertSame(Animal::Rabbit->bankLimit() - 5, $state->bankCount(Animal::Rabbit));
    }

    public function test_invalid_game_code_redirects_to_lobby_with_error_message(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->followingRedirects()
            ->get(route('games.join', ['code' => 'NOPE99']))
            ->assertOk()
            ->assertSee('data-test="lobby-error-alert"', false)
            ->assertSee('Nie znaleziono pokoju o podanym kodzie.');
    }

    public function test_cannot_join_single_player_or_ai_game(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();

        foreach ([GameMode::Single, GameMode::Ai] as $mode) {
            $game = Game::factory()->create([
                'mode' => $mode,
                'status' => GameStatus::Waiting,
                'state' => GameState::initial([1])->toArray(),
            ]);

            GamePlayer::factory()->create([
                'game_id' => $game->id,
                'user_id' => $owner->id,
                'seat' => 1,
            ]);

            $this->actingAs($otherUser)
                ->get(route('games.join', ['code' => $game->code]))
                ->assertRedirect(route('lobby'))
                ->assertSessionHas('error', "Do tego trybu gry ({$mode->label()}) nie można dołączyć przez link.");

            $this->assertSame(1, GamePlayer::query()->where('game_id', $game->id)->count());
        }
    }

    public function test_cannot_join_game_in_non_waiting_statuses(): void
    {
        $host = User::factory()->create();
        $otherUser = User::factory()->create();

        foreach ([GameStatus::InProgress, GameStatus::Finished, GameStatus::Abandoned] as $status) {
            $game = Game::factory()->create([
                'mode' => GameMode::Pvp,
                'status' => $status,
                'state' => GameState::initial([1])->toArray(),
            ]);

            GamePlayer::factory()->create([
                'game_id' => $game->id,
                'user_id' => $host->id,
                'seat' => 1,
            ]);

            $this->actingAs($otherUser)
                ->get(route('games.join', ['code' => $game->code]))
                ->assertRedirect(route('lobby'))
                ->assertSessionHas('error', "Nie można dołączyć do gry w statusie '{$status->label()}'.");

            $this->assertSame(1, GamePlayer::query()->where('game_id', $game->id)->count());
        }
    }

    public function test_existing_active_participant_reopening_join_link_is_redirected_without_duplicating_player(): void
    {
        $host = User::factory()->create();
        $guest = User::factory()->create();
        $game = $this->createWaitingPvpRoom($host);

        $this->actingAs($guest)
            ->get(route('games.join', ['code' => $game->code]))
            ->assertRedirect(route('games.show', $game));

        $this->actingAs($host)
            ->get(route('games.join', ['code' => $game->code]))
            ->assertRedirect(route('games.show', $game));

        $this->actingAs($guest)
            ->get(route('games.join', ['code' => $game->code]))
            ->assertRedirect(route('games.show', $game));

        $freshGame = $game->fresh();
        $state = GameState::fromArray($freshGame->state ?? []);

        $this->assertSame(2, GamePlayer::query()->where('game_id', $game->id)->count());
        $this->assertSame(Animal::Rabbit->bankLimit() - 2, $state->bankCount(Animal::Rabbit));
        $this->assertCount(1, $state->log());
    }

    public function test_player_who_left_waiting_room_frees_seat_and_can_rejoin(): void
    {
        $host = User::factory()->create();
        $guest = User::factory()->create();
        $game = $this->createWaitingPvpRoom($host);

        $this->actingAs($guest)
            ->get(route('games.join', ['code' => $game->code]))
            ->assertRedirect(route('games.show', $game));

        $this->actingAs($guest)
            ->post(route('games.abandon', $game))
            ->assertRedirect(route('lobby'));

        $this->assertDatabaseMissing('game_players', [
            'game_id' => $game->id,
            'user_id' => $guest->id,
        ]);

        $afterLeaveState = GameState::fromArray($game->fresh()->state ?? []);
        $this->assertFalse($afterLeaveState->hasSeat(2));
        $this->assertSame(Animal::Rabbit->bankLimit() - 1, $afterLeaveState->bankCount(Animal::Rabbit));

        $this->actingAs($guest)
            ->get(route('games.join', ['code' => $game->code]))
            ->assertRedirect(route('games.show', $game));

        $rejoinedPlayer = GamePlayer::query()
            ->where('game_id', $game->id)
            ->where('user_id', $guest->id)
            ->firstOrFail();

        $afterRejoinState = GameState::fromArray($game->fresh()->state ?? []);

        $this->assertSame(2, $rejoinedPlayer->seat);
        $this->assertNull($rejoinedPlayer->result);
        $this->assertSame(2, GamePlayer::query()->where('game_id', $game->id)->count());
        $this->assertSame(Animal::Rabbit->bankLimit() - 2, $afterRejoinState->bankCount(Animal::Rabbit));
    }

    public function test_waiting_room_renders_polling_and_updated_player_list_after_guest_joins(): void
    {
        $host = User::factory()->create(['name' => 'Gospodarz']);
        $guest = User::factory()->create(['name' => 'Gość Pokoju']);
        $game = $this->createWaitingPvpRoom($host);

        $this->actingAs($guest)
            ->get(route('games.join', ['code' => $game->code]))
            ->assertRedirect(route('games.show', $game));

        $this->actingAs($host)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('wire:poll.2s.visible', false)
            ->assertSee('2 / 5 graczy')
            ->assertSee('data-test="waiting-player-seat-1"', false)
            ->assertSee('data-test="waiting-player-seat-2"', false)
            ->assertSee('Gospodarz')
            ->assertSee('Gość Pokoju');

        $singleGame = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'state' => GameState::initial([1])->toArray(),
        ]);

        GamePlayer::factory()->create([
            'game_id' => $singleGame->id,
            'user_id' => $host->id,
            'seat' => 1,
        ]);

        $this->actingAs($host)
            ->get(route('games.show', $singleGame))
            ->assertOk()
            ->assertDontSee('wire:poll.2s.visible', false);
    }

    private function createWaitingPvpRoom(User $host): Game
    {
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::Waiting,
            'state' => GameState::initial([1])->toArray(),
        ]);

        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $host->id,
            'seat' => 1,
            'is_ai' => false,
            'result' => null,
        ]);

        return $game;
    }
}

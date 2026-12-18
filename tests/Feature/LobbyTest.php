<?php

namespace Tests\Feature;

use App\Domain\Game\Actions\CreateGameAction;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class LobbyTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_login_from_lobby(): void
    {
        $response = $this->get(route('lobby'));

        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_user_sees_only_their_own_games(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $ownGame = Game::factory()->create([
            'code' => 'OWN111',
            'status' => GameStatus::Waiting,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $ownGame->id,
            'user_id' => $user->id,
        ]);

        $otherGame = Game::factory()->create([
            'code' => 'OTH222',
            'status' => GameStatus::Waiting,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $otherGame->id,
            'user_id' => $otherUser->id,
        ]);

        $this->actingAs($user);

        $response = $this->get(route('lobby'));

        $response->assertOk();
        $response->assertSee('OWN111');
        $response->assertDontSee('OTH222');
    }

    public function test_default_filter_hides_finished_and_abandoned_games(): void
    {
        $user = User::factory()->create();

        $waitingGame = Game::factory()->create([
            'code' => 'WAIT01',
            'status' => GameStatus::Waiting,
        ]);
        GamePlayer::factory()->create(['game_id' => $waitingGame->id, 'user_id' => $user->id]);

        $inProgressGame = Game::factory()->create([
            'code' => 'PROG02',
            'status' => GameStatus::InProgress,
        ]);
        GamePlayer::factory()->create(['game_id' => $inProgressGame->id, 'user_id' => $user->id]);

        $finishedGame = Game::factory()->create([
            'code' => 'FIN003',
            'status' => GameStatus::Finished,
        ]);
        GamePlayer::factory()->create(['game_id' => $finishedGame->id, 'user_id' => $user->id]);

        $abandonedGame = Game::factory()->create([
            'code' => 'ABND04',
            'status' => GameStatus::Abandoned,
        ]);
        GamePlayer::factory()->create(['game_id' => $abandonedGame->id, 'user_id' => $user->id]);

        $this->actingAs($user);

        Livewire::test('pages::lobby')
            ->assertSet('onlyActive', true)
            ->assertSee('WAIT01')
            ->assertSee('PROG02')
            ->assertDontSee('FIN003')
            ->assertDontSee('ABND04');
    }

    public function test_disabling_active_filter_shows_finished_and_abandoned_games(): void
    {
        $user = User::factory()->create();

        $finishedGame = Game::factory()->create([
            'code' => 'FIN003',
            'status' => GameStatus::Finished,
            'mode' => GameMode::Ai,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $finishedGame->id,
            'user_id' => $user->id,
            'result' => GameResult::Win,
        ]);

        $abandonedGame = Game::factory()->create([
            'code' => 'ABND04',
            'status' => GameStatus::Abandoned,
            'mode' => GameMode::Single,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $abandonedGame->id,
            'user_id' => $user->id,
            'result' => GameResult::Loss,
        ]);

        $this->actingAs($user);

        Livewire::test('pages::lobby')
            ->set('onlyActive', false)
            ->assertSee('FIN003')
            ->assertSee('ABND04')
            ->assertSee('Zakończona')
            ->assertSee('Porzucona')
            ->assertSee('Wygrana')
            ->assertSee('Przegrana');
    }

    public function test_lobby_modal_renders_all_modes_with_only_single_enabled(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = $this->get(route('lobby'));

        $response->assertOk()
            ->assertSee('action="'.route('games.store').'"', false)
            ->assertSee('value="single"', false)
            ->assertSee('value="ai"', false)
            ->assertSee('value="pvp"', false)
            ->assertSee('Wkrótce')
            ->assertSee('Rozgrywka jednoosobowa przeciwko bankowi.');
    }

    public function test_starting_a_new_game_creates_game_and_player_records(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = $this->post(route('games.store'), [
            'mode' => GameMode::Single->value,
        ]);

        $game = Game::query()->first();

        $this->assertNotNull($game);
        $this->assertNotEmpty($game->code);
        $this->assertSame(6, strlen($game->code));
        $this->assertSame(GameMode::Single, $game->mode);
        $this->assertSame(GameStatus::InProgress, $game->status);
        $response->assertRedirect(route('games.show', $game));

        $player = GamePlayer::query()->where('game_id', $game->id)->first();

        $this->assertNotNull($player);
        $this->assertSame($user->id, $player->user_id);
        $this->assertSame(1, $player->seat);
        $this->assertFalse($player->is_ai);
        $this->assertNull($player->result);

        $this->post(route('games.store'), [
            'mode' => GameMode::Single->value,
        ])->assertRedirect();

        $this->assertSame(2, Game::query()->count());
        $this->assertSame(2, Game::query()->distinct('code')->count('code'));
    }

    public function test_create_game_action_retries_when_generated_code_collides(): void
    {
        $user = User::factory()->create();
        Game::factory()->create(['code' => 'DUP123']);

        Str::createRandomStringsUsingSequence(['DUP123', 'UNQ456']);

        try {
            $game = app(CreateGameAction::class)->execute($user);
        } finally {
            Str::createRandomStringsNormally();
        }

        $this->assertSame('UNQ456', $game->code);
        $this->assertSame(1, GamePlayer::query()->where('game_id', $game->id)->count());
    }

    public function test_enums_provide_polish_labels(): void
    {
        $this->assertSame('Oczekująca', GameStatus::Waiting->label());
        $this->assertSame('W trakcie', GameStatus::InProgress->label());
        $this->assertSame('Zakończona', GameStatus::Finished->label());
        $this->assertSame('Porzucona', GameStatus::Abandoned->label());

        $this->assertSame('Gra solo', GameMode::Single->label());
        $this->assertSame('Z komputerem', GameMode::Ai->label());
        $this->assertSame('1v1', GameMode::Pvp->label());

        $this->assertSame('Wygrana', GameResult::Win->label());
        $this->assertSame('Przegrana', GameResult::Loss->label());
        $this->assertSame('Remis', GameResult::Draw->label());
    }
}

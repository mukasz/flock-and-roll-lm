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

    public function test_lobby_modal_renders_all_modes_enabled_without_extra_ai_button(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user);

        $response = $this->get(route('lobby'));

        $response->assertOk()
            ->assertSee('action="'.route('games.store').'"', false)
            ->assertSee('value="single"', false)
            ->assertSee('value="ai"', false)
            ->assertSee('value="pvp"', false)
            ->assertDontSee('Wkrótce')
            ->assertSee('Rozgrywka jednoosobowa przeciwko bankowi.')
            ->assertSee('Rozgrywka przeciwko prostemu botowi (1v1).')
            ->assertSee('Pokój wieloosobowy dla 2–5 graczy online.');

        $html = $response->getContent();
        $this->assertIsString($html);

        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        $xpath = new \DOMXPath($document);

        $singleInput = $xpath->query("//*[@data-test='mode-single']")->item(0);
        $aiInput = $xpath->query("//*[@data-test='mode-ai']")->item(0);
        $pvpInput = $xpath->query("//*[@data-test='mode-pvp']")->item(0);

        $this->assertInstanceOf(\DOMElement::class, $singleInput);
        $this->assertFalse($singleInput->hasAttribute('disabled'));
        $this->assertTrue($singleInput->hasAttribute('checked'));

        $this->assertInstanceOf(\DOMElement::class, $pvpInput);
        $this->assertFalse($pvpInput->hasAttribute('disabled'));

        $this->assertInstanceOf(\DOMElement::class, $aiInput);
        $this->assertFalse($aiInput->hasAttribute('disabled'));

        $aiInputs = $xpath->query("//input[@name='mode' and @value='ai']");
        $this->assertNotFalse($aiInputs);
        $this->assertSame(1, $aiInputs->length);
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
        $this->assertSame('PvP (2–5 graczy)', GameMode::Pvp->label());

        $this->assertSame('Wygrana', GameResult::Win->label());
        $this->assertSame('Przegrana', GameResult::Loss->label());
        $this->assertSame('Remis', GameResult::Draw->label());
    }

    public function test_active_games_show_resume_button_linking_to_game_page(): void
    {
        $user = User::factory()->create();

        $waitingGame = Game::factory()->create([
            'code' => 'WAIT11',
            'status' => GameStatus::Waiting,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $waitingGame->id,
            'user_id' => $user->id,
        ]);

        $inProgressGame = Game::factory()->create([
            'code' => 'PROG22',
            'status' => GameStatus::InProgress,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $inProgressGame->id,
            'user_id' => $user->id,
        ]);

        $this->actingAs($user);

        Livewire::test('pages::lobby')
            ->assertSee('href="'.route('games.show', $waitingGame).'"', false)
            ->assertSee('href="'.route('games.show', $inProgressGame).'"', false)
            ->assertSee('data-test="resume-game-WAIT11"', false)
            ->assertSee('data-test="resume-game-PROG22"', false)
            ->assertSee('data-test="game-code-link-WAIT11"', false)
            ->assertSee('data-test="game-code-link-PROG22"', false)
            ->assertSee('Poczekalnia')
            ->assertSee('Wróć do gry')
            ->assertDontSee('Podgląd');
    }

    public function test_archived_games_show_preview_button_linking_to_game_page_when_filter_disabled(): void
    {
        $user = User::factory()->create();

        $finishedGame = Game::factory()->create([
            'code' => 'FIN333',
            'status' => GameStatus::Finished,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $finishedGame->id,
            'user_id' => $user->id,
            'result' => GameResult::Win,
        ]);

        $abandonedGame = Game::factory()->create([
            'code' => 'ABND44',
            'status' => GameStatus::Abandoned,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $abandonedGame->id,
            'user_id' => $user->id,
            'result' => GameResult::Loss,
        ]);

        $this->actingAs($user);

        Livewire::test('pages::lobby')
            ->set('onlyActive', false)
            ->assertSee('href="'.route('games.show', $finishedGame).'"', false)
            ->assertSee('href="'.route('games.show', $abandonedGame).'"', false)
            ->assertSee('data-test="view-game-FIN333"', false)
            ->assertSee('data-test="view-game-ABND44"', false)
            ->assertSee('Podgląd')
            ->assertDontSee('Poczekalnia')
            ->assertDontSee('Wróć do gry');
    }

    public function test_lobby_displays_pvp_mode_and_player_count_with_contextual_action_labels(): void
    {
        $host = User::factory()->create();
        $guestA = User::factory()->create();
        $guestB = User::factory()->create();

        $waitingPvp = Game::factory()->create([
            'code' => 'PVPWT1',
            'mode' => GameMode::Pvp,
            'status' => GameStatus::Waiting,
        ]);
        GamePlayer::factory()->create(['game_id' => $waitingPvp->id, 'user_id' => $host->id, 'seat' => 1]);
        GamePlayer::factory()->create(['game_id' => $waitingPvp->id, 'user_id' => $guestA->id, 'seat' => 2]);
        $leavingGuest = GamePlayer::factory()->create(['game_id' => $waitingPvp->id, 'user_id' => $guestB->id, 'seat' => 3]);

        $inProgressPvp = Game::factory()->create([
            'code' => 'PVPIP2',
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
        ]);
        GamePlayer::factory()->create(['game_id' => $inProgressPvp->id, 'user_id' => $host->id, 'seat' => 1]);
        GamePlayer::factory()->create(['game_id' => $inProgressPvp->id, 'user_id' => $guestA->id, 'seat' => 2]);

        $singleGame = Game::factory()->create([
            'code' => 'SGL003',
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
        ]);
        GamePlayer::factory()->create(['game_id' => $singleGame->id, 'user_id' => $host->id, 'seat' => 1]);

        $this->actingAs($host);

        $component = Livewire::test('pages::lobby')
            ->assertSee(GameMode::Pvp->label())
            ->assertSee('Poczekalnia')
            ->assertSee('Wróć do gry');

        $html = $component->html();
        $this->assertSame('3/5 graczy', $this->extractDataTestText($html, 'game-players-count-PVPWT1'));
        $this->assertSame('2/5 graczy', $this->extractDataTestText($html, 'game-players-count-PVPIP2'));
        $this->assertSame('—', $this->extractDataTestText($html, 'game-players-count-SGL003'));

        $leavingGuest->delete();

        $updatedHtml = Livewire::test('pages::lobby')->html();
        $this->assertSame('2/5 graczy', $this->extractDataTestText($updatedHtml, 'game-players-count-PVPWT1'));
        $this->assertSame('2/5 graczy', $this->extractDataTestText($updatedHtml, 'game-players-count-PVPIP2'));
    }

    private function extractDataTestText(string $html, string $dataTest): string
    {
        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        $xpath = new \DOMXPath($document);

        $node = $xpath->query("//*[@data-test='{$dataTest}']")->item(0);
        $this->assertInstanceOf(\DOMElement::class, $node, "Element [data-test={$dataTest}] not found.");

        return trim($node->textContent);
    }

    public function test_participant_can_view_own_games_and_other_user_receives_forbidden(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();

        $games = [
            Game::factory()->create(['code' => 'WAI000', 'status' => GameStatus::Waiting]),
            Game::factory()->create(['code' => 'ACT100', 'status' => GameStatus::InProgress]),
            Game::factory()->create(['code' => 'FIN200', 'status' => GameStatus::Finished]),
            Game::factory()->create(['code' => 'ABN300', 'status' => GameStatus::Abandoned]),
        ];

        foreach ($games as $game) {
            GamePlayer::factory()->create([
                'game_id' => $game->id,
                'user_id' => $owner->id,
            ]);

            $this->actingAs($owner)
                ->get(route('games.show', $game))
                ->assertOk()
                ->assertSee($game->code);

            $this->actingAs($otherUser)
                ->get(route('games.show', $game))
                ->assertForbidden();
        }
    }

    public function test_guests_are_redirected_to_login_from_game_page(): void
    {
        $game = Game::factory()->create([
            'code' => 'GST999',
            'status' => GameStatus::InProgress,
        ]);

        $this->get(route('games.show', $game))
            ->assertRedirect(route('login'));
    }

    public function test_game_status_is_active_returns_expected_values(): void
    {
        $this->assertTrue(GameStatus::Waiting->isActive());
        $this->assertTrue(GameStatus::InProgress->isActive());
        $this->assertFalse(GameStatus::Finished->isActive());
        $this->assertFalse(GameStatus::Abandoned->isActive());
    }

    public function test_authenticated_pages_render_simplified_header_without_sidebar_or_starter_links(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'code' => 'HDR123',
            'status' => GameStatus::InProgress,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
        ]);

        $pages = [
            route('lobby'),
            route('games.show', $game),
            route('profile.edit'),
        ];

        foreach ($pages as $url) {
            $this->actingAs($user)
                ->get($url)
                ->assertOk()
                ->assertSee('Flock &amp; Roll', false)
                ->assertSee('href="'.route('lobby').'"', false)
                ->assertSee('data-test="user-menu-button"', false)
                ->assertSee('href="'.route('profile.edit').'"', false)
                ->assertSee('data-test="settings-menu-item"', false)
                ->assertSee('action="'.route('logout').'"', false)
                ->assertSee('data-test="logout-button"', false)
                ->assertSee('Ustawienia')
                ->assertSee('Wyloguj się')
                ->assertSee($user->name)
                ->assertSee($user->email)
                ->assertDontSee('data-flux-sidebar-cloak', false)
                ->assertDontSee('data-flux-sidebar-toggle', false)
                ->assertDontSee('https://github.com/laravel/livewire-starter-kit', false)
                ->assertDontSee('https://laravel.com/docs/starter-kits#livewire', false)
                ->assertDontSee('Repository')
                ->assertDontSee('Documentation');
        }
    }
}

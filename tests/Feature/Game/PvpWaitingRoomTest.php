<?php

namespace Tests\Feature\Game;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PvpWaitingRoomTest extends TestCase
{
    use RefreshDatabase;

    public function test_lobby_renders_create_pvp_game_button(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('lobby'))
            ->assertOk()
            ->assertSee('Nowa gra PvP')
            ->assertSee('data-test="create-pvp-game-button"', false)
            ->assertSee('action="'.route('games.store').'"', false)
            ->assertSee('name="mode" value="'.GameMode::Pvp->value.'"', false);
    }

    public function test_authenticated_user_can_create_pvp_room_and_is_redirected_to_waiting_room(): void
    {
        $host = User::factory()->create();

        $response = $this->actingAs($host)->post(route('games.store'), [
            'mode' => GameMode::Pvp->value,
        ]);

        $game = Game::query()->first();

        $this->assertNotNull($game);
        $this->assertSame(GameMode::Pvp, $game->mode);
        $this->assertSame(GameStatus::Waiting, $game->status);
        $this->assertSame(6, strlen($game->code));
        $this->assertEquals(GameState::initial([1])->toArray(), $game->state);

        $player = GamePlayer::query()->where('game_id', $game->id)->first();

        $this->assertNotNull($player);
        $this->assertSame($host->id, $player->user_id);
        $this->assertSame(1, $player->seat);
        $this->assertFalse($player->is_ai);
        $this->assertNull($player->result);

        $response->assertRedirect(route('games.show', $game));
    }

    public function test_guest_cannot_create_pvp_room(): void
    {
        $this->post(route('games.store'), [
            'mode' => GameMode::Pvp->value,
        ])->assertRedirect(route('login'));

        $this->assertSame(0, Game::query()->count());
        $this->assertSame(0, GamePlayer::query()->count());
    }

    public function test_created_pvp_room_is_visible_in_lobby_as_active_waiting_game(): void
    {
        $host = User::factory()->create();

        $this->actingAs($host)->post(route('games.store'), [
            'mode' => GameMode::Pvp->value,
        ]);

        $game = Game::query()->firstOrFail();

        $this->actingAs($host)
            ->get(route('lobby'))
            ->assertOk()
            ->assertSee($game->code)
            ->assertSee(GameStatus::Waiting->label())
            ->assertSee(GameMode::Pvp->label())
            ->assertSee('data-test="game-players-count-'.$game->code.'"', false)
            ->assertSee('1/5 graczy')
            ->assertSee('data-test="resume-game-'.$game->code.'"', false)
            ->assertSee('Poczekalnia');
    }

    public function test_waiting_room_renders_players_invite_link_copy_button_and_disabled_start_button_for_host(): void
    {
        $host = User::factory()->create(['name' => 'Jan Gospodarz']);

        $this->actingAs($host)->post(route('games.store'), [
            'mode' => GameMode::Pvp->value,
        ]);

        $game = Game::query()->firstOrFail();
        $expectedInviteUrl = url('/games/join/'.$game->code);

        $response = $this->actingAs($host)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('wire:poll.2s.visible', false)
            ->assertSee('data-test="waiting-room-panel"', false)
            ->assertSee('data-test="waiting-players-list"', false)
            ->assertSee('data-test="waiting-player-seat-1"', false)
            ->assertSee('Jan Gospodarz')
            ->assertSee('Miejsce 1')
            ->assertSee('Host')
            ->assertSee('data-test="invite-link-input"', false)
            ->assertSee($expectedInviteUrl, false)
            ->assertSee('data-test="copy-invite-link-button"', false)
            ->assertSee('Kopiuj link')
            ->assertSee('data-test="start-pvp-game-button"', false)
            ->assertSee('data-test="min-players-hint"', false)
            ->assertDontSee('data-test="player-herd-panel"', false)
            ->assertDontSee('data-test="trade-panel"', false)
            ->assertDontSee('data-test="roll-dice-button"', false)
            ->assertDontSee('data-test="toggle-bank-button"', false);

        $html = $response->getContent();
        $this->assertIsString($html);

        $xpath = $this->createXPath($html);
        $startButton = $xpath->query("//*[@data-test='start-pvp-game-button']")->item(0);

        $this->assertInstanceOf(\DOMElement::class, $startButton);
        $this->assertTrue($startButton->hasAttribute('disabled'));
    }

    public function test_waiting_room_hides_start_button_for_non_host_participant(): void
    {
        $host = User::factory()->create(['name' => 'Gospodarz']);
        $guest = User::factory()->create(['name' => 'Dołączający']);

        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::Waiting,
            'state' => GameState::initial([1, 2])->toArray(),
        ]);

        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $host->id,
            'seat' => 1,
        ]);

        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $guest->id,
            'seat' => 2,
        ]);

        $this->actingAs($guest)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('data-test="waiting-room-panel"', false)
            ->assertSee('data-test="waiting-player-seat-1"', false)
            ->assertSee('data-test="waiting-player-seat-2"', false)
            ->assertSee('Gospodarz')
            ->assertSee('Dołączający')
            ->assertSee('2 / 5 graczy')
            ->assertSee('data-test="waiting-for-host-hint"', false)
            ->assertDontSee('data-test="start-pvp-game-button"', false);
    }

    public function test_non_participant_cannot_view_pvp_waiting_room(): void
    {
        $host = User::factory()->create();
        $stranger = User::factory()->create();

        $this->actingAs($host)->post(route('games.store'), [
            'mode' => GameMode::Pvp->value,
        ]);

        $game = Game::query()->firstOrFail();

        $this->actingAs($stranger)
            ->get(route('games.show', $game))
            ->assertForbidden();
    }

    public function test_host_can_abandon_pvp_waiting_room(): void
    {
        $host = User::factory()->create();

        $this->actingAs($host)->post(route('games.store'), [
            'mode' => GameMode::Pvp->value,
        ]);

        $game = Game::query()->firstOrFail();
        $player = GamePlayer::query()->where('game_id', $game->id)->firstOrFail();

        $this->actingAs($host)
            ->post(route('games.abandon', $game))
            ->assertRedirect(route('lobby'))
            ->assertSessionHas('status', 'Gra została opuszczona.');

        $this->assertSame(GameStatus::Abandoned, $game->fresh()->status);
        $this->assertSame(GameResult::Loss, $player->fresh()->result);
    }

    public function test_non_host_can_abandon_pvp_waiting_room_without_closing_room_or_appearing_in_waiting_list(): void
    {
        $host = User::factory()->create(['name' => 'Gospodarz']);
        $guest = User::factory()->create(['name' => 'Opuszczający']);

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

        $this->actingAs($guest)
            ->post(route('games.abandon', $game))
            ->assertRedirect(route('lobby'))
            ->assertSessionHas('status', 'Gra została opuszczona.');

        $freshGame = $game->fresh();
        $state = GameState::fromArray($freshGame->state ?? []);
        $log = $state->log();

        $this->assertSame(GameStatus::Waiting, $freshGame->status);
        $this->assertNull($hostPlayer->fresh()->result);
        $this->assertDatabaseMissing('game_players', ['id' => $guestPlayer->id]);
        $this->assertFalse($state->hasSeat(2));
        $this->assertSame(Animal::Rabbit->bankLimit() - 1, $state->bankCount(Animal::Rabbit));
        $this->assertCount(1, $log);
        $this->assertSame('abandon', $log[0]['type']);
        $this->assertSame(2, $log[0]['seat']);

        $this->actingAs($host)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('1 / 5 graczy')
            ->assertSee('data-test="waiting-player-seat-1"', false)
            ->assertSee('Gospodarz')
            ->assertDontSee('data-test="waiting-player-seat-2"', false)
            ->assertDontSee('Opuszczający');
    }

    public function test_single_player_mode_still_works_unchanged(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('games.store'), [
                'mode' => GameMode::Single->value,
            ])
            ->assertRedirect();

        $game = Game::query()->firstOrFail();

        $this->assertSame(GameMode::Single, $game->mode);
        $this->assertSame(GameStatus::InProgress, $game->status);

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('data-test="player-herd-panel"', false)
            ->assertDontSee('data-test="waiting-room-panel"', false);
    }

    private function createXPath(string $html): \DOMXPath
    {
        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();

        return new \DOMXPath($document);
    }
}

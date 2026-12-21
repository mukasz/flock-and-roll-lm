<?php

namespace Tests\Feature\Game;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StartGameTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_start_game(): void
    {
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::Waiting,
            'state' => GameState::initial([1, 2])->toArray(),
        ]);

        $this->post(route('games.start', $game))
            ->assertRedirect(route('login'));

        $this->assertSame(GameStatus::Waiting, $game->fresh()->status);
    }

    public function test_non_participant_cannot_start_game(): void
    {
        $host = User::factory()->create();
        $guest = User::factory()->create();
        $stranger = User::factory()->create();

        $game = $this->createWaitingPvpGame([$host, $guest]);

        $this->actingAs($stranger)
            ->post(route('games.start', $game))
            ->assertForbidden();

        $this->assertSame(GameStatus::Waiting, $game->fresh()->status);
    }

    public function test_host_can_start_pvp_game_with_two_players(): void
    {
        $host = User::factory()->create();
        $guest = User::factory()->create();

        $game = $this->createWaitingPvpGame([$host, $guest]);

        $this->actingAs($host)
            ->post(route('games.start', $game))
            ->assertRedirect(route('games.show', $game))
            ->assertSessionMissing('error');

        $freshGame = $game->fresh();
        $state = GameState::fromArray($freshGame->state ?? []);
        $log = $state->log();

        $this->assertSame(GameStatus::InProgress, $freshGame->status);
        $this->assertSame(1, $freshGame->current_seat);
        $this->assertSame(TurnPhase::Trade, $freshGame->phase);
        $this->assertSame(1, $freshGame->turn_count);
        $this->assertSame(1, $state->herdCount(1, Animal::Rabbit));
        $this->assertSame(1, $state->herdCount(2, Animal::Rabbit));
        $this->assertSame(Animal::Rabbit->bankLimit() - 2, $state->bankCount(Animal::Rabbit));
        $this->assertCount(1, $log);
        $this->assertSame('start', $log[0]['type']);
        $this->assertSame(1, $log[0]['seat']);
    }

    public function test_host_can_start_pvp_game_with_five_players(): void
    {
        $players = User::factory()->count(5)->create()->all();
        $host = $players[0];

        $game = $this->createWaitingPvpGame($players);

        $this->actingAs($host)
            ->post(route('games.start', $game))
            ->assertRedirect(route('games.show', $game))
            ->assertSessionMissing('error');

        $freshGame = $game->fresh();
        $state = GameState::fromArray($freshGame->state ?? []);

        $this->assertSame(GameStatus::InProgress, $freshGame->status);
        $this->assertSame(Animal::Rabbit->bankLimit() - 5, $state->bankCount(Animal::Rabbit));

        for ($seat = 1; $seat <= 5; $seat++) {
            $this->assertSame(1, $state->herdCount($seat, Animal::Rabbit));
        }
    }

    public function test_host_cannot_start_pvp_game_with_only_one_player(): void
    {
        $host = User::factory()->create();

        $game = $this->createWaitingPvpGame([$host]);

        $this->actingAs($host)
            ->post(route('games.start', $game))
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error');

        $this->assertSame(GameStatus::Waiting, $game->fresh()->status);
    }

    public function test_host_cannot_start_pvp_game_with_more_than_five_players(): void
    {
        $players = User::factory()->count(6)->create()->all();
        $host = $players[0];

        $game = $this->createWaitingPvpGame($players);

        $this->actingAs($host)
            ->post(route('games.start', $game))
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error');

        $this->assertSame(GameStatus::Waiting, $game->fresh()->status);
    }

    public function test_non_host_cannot_start_pvp_game(): void
    {
        $host = User::factory()->create();
        $guest = User::factory()->create();

        $game = $this->createWaitingPvpGame([$host, $guest]);

        $this->actingAs($guest)
            ->post(route('games.start', $game))
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error');

        $this->assertSame(GameStatus::Waiting, $game->fresh()->status);
    }

    public function test_cannot_start_game_in_non_waiting_statuses(): void
    {
        $host = User::factory()->create();
        $guest = User::factory()->create();

        foreach ([GameStatus::InProgress, GameStatus::Finished, GameStatus::Abandoned] as $status) {
            $game = $this->createWaitingPvpGame([$host, $guest]);
            $game->update([
                'status' => $status,
                'turn_count' => 3,
                'current_seat' => 2,
                'phase' => TurnPhase::Roll,
            ]);

            $this->actingAs($host)
                ->post(route('games.start', $game))
                ->assertRedirect(route('games.show', $game))
                ->assertSessionHas('error');

            $freshGame = $game->fresh();
            $this->assertSame($status, $freshGame->status);
            $this->assertSame(3, $freshGame->turn_count);
            $this->assertSame(2, $freshGame->current_seat);
            $this->assertSame(TurnPhase::Roll, $freshGame->phase);
        }
    }

    public function test_cannot_start_single_player_game(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::Waiting,
            'state' => GameState::initial([1])->toArray(),
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
        ]);

        $this->actingAs($user)
            ->post(route('games.start', $game))
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error');

        $this->assertSame(GameStatus::Waiting, $game->fresh()->status);
    }

    public function test_waiting_room_enables_start_button_for_host_with_at_least_two_players(): void
    {
        $host = User::factory()->create();
        $guest = User::factory()->create();

        $game = $this->createWaitingPvpGame([$host, $guest]);

        $response = $this->actingAs($host)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('action="'.route('games.start', $game).'"', false)
            ->assertSee('data-test="start-pvp-game-button"', false)
            ->assertSee('data-test="ready-to-start-hint"', false)
            ->assertDontSee('data-test="min-players-hint"', false);

        $html = $response->getContent();
        $this->assertIsString($html);

        $xpath = $this->createXPath($html);
        $startButton = $xpath->query("//*[@data-test='start-pvp-game-button']")->item(0);

        $this->assertInstanceOf(\DOMElement::class, $startButton);
        $this->assertFalse($startButton->hasAttribute('disabled'));
    }

    /**
     * @param  list<User>  $users
     */
    private function createWaitingPvpGame(array $users): Game
    {
        $seats = range(1, count($users));

        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::Waiting,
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

        return $game;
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

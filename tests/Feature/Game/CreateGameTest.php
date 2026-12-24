<?php

namespace Tests\Feature\Game;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Strategies\AiGameStrategy;
use App\Domain\Game\Strategies\GameModeStrategyResolver;
use App\Domain\Game\Strategies\PvpGameStrategy;
use App\Domain\Game\Strategies\SinglePlayerStrategy;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateGameTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_create_single_player_game_via_post(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('games.store'), [
            'mode' => GameMode::Single->value,
        ]);

        $game = Game::query()->first();

        $this->assertNotNull($game);
        $this->assertSame(GameMode::Single, $game->mode);
        $this->assertSame(GameStatus::InProgress, $game->status);
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertSame(1, $game->turn_count);
        $this->assertSame(1, $game->current_seat);
        $this->assertEquals(GameState::initial([1])->toArray(), $game->state);

        $player = GamePlayer::query()->where('game_id', $game->id)->first();

        $this->assertNotNull($player);
        $this->assertSame($user->id, $player->user_id);
        $this->assertSame(1, $player->seat);
        $this->assertFalse($player->is_ai);
        $this->assertNull($player->result);

        $response->assertRedirect(route('games.show', $game));
    }

    public function test_authenticated_user_can_create_ai_game_via_post(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('games.store'), [
            'mode' => GameMode::Ai->value,
        ]);

        $game = Game::query()->first();

        $this->assertNotNull($game);
        $this->assertSame(GameMode::Ai, $game->mode);
        $this->assertSame(GameStatus::InProgress, $game->status);
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertSame(1, $game->turn_count);
        $this->assertSame(1, $game->current_seat);

        $state = GameState::fromArray($game->state ?? []);
        $this->assertSame(58, $state->bankCount(Animal::Rabbit));
        $this->assertSame(1, $state->herdCount(1, Animal::Rabbit));
        $this->assertSame(1, $state->herdCount(2, Animal::Rabbit));

        $players = GamePlayer::query()
            ->where('game_id', $game->id)
            ->orderBy('seat')
            ->get();

        $this->assertCount(2, $players);

        $this->assertSame(1, $players[0]->seat);
        $this->assertSame($user->id, $players[0]->user_id);
        $this->assertFalse($players[0]->is_ai);
        $this->assertNull($players[0]->result);

        $this->assertSame(2, $players[1]->seat);
        $this->assertNull($players[1]->user_id);
        $this->assertTrue($players[1]->is_ai);
        $this->assertNull($players[1]->result);

        $response->assertRedirect(route('games.show', $game));
    }

    public function test_missing_or_invalid_mode_is_rejected_with_422(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->postJson(route('games.store'), [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mode']);

        $this->actingAs($user)
            ->postJson(route('games.store'), ['mode' => 'unknown'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mode']);

        $this->assertSame(0, Game::query()->count());
    }

    public function test_guest_cannot_create_game(): void
    {
        $response = $this->post(route('games.store'), [
            'mode' => GameMode::Single->value,
        ]);

        $response->assertRedirect(route('login'));
        $this->assertSame(0, Game::query()->count());
    }

    public function test_game_mode_strategy_resolver_resolves_single_pvp_and_ai(): void
    {
        $resolver = app(GameModeStrategyResolver::class);

        $this->assertInstanceOf(SinglePlayerStrategy::class, $resolver->resolve(GameMode::Single));
        $this->assertInstanceOf(PvpGameStrategy::class, $resolver->resolve(GameMode::Pvp));
        $this->assertInstanceOf(AiGameStrategy::class, $resolver->resolve(GameMode::Ai));
    }

    public function test_participant_can_view_game_page_and_non_participant_gets_403(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();

        $game = Game::factory()->create([
            'code' => 'ABC123',
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $owner->id,
            'seat' => 1,
        ]);

        $this->get(route('games.show', $game))
            ->assertRedirect(route('login'));

        $this->actingAs($stranger)
            ->get(route('games.show', $game))
            ->assertForbidden();

        $this->actingAs($owner)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('ABC123')
            ->assertSee('Gra solo')
            ->assertSee('Wymiana')
            ->assertSee('1');
    }

    public function test_game_screen_renders_player_herd_and_bank_pools(): void
    {
        $owner = User::factory()->create();

        $this->actingAs($owner)->post(route('games.store'), [
            'mode' => GameMode::Single->value,
        ]);

        $game = Game::query()->firstOrFail();

        $response = $this->actingAs($owner)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('player-herd-panel')
            ->assertSee('Twoje stado')
            ->assertSee('toggle-bank-button')
            ->assertSee('bank-panel')
            ->assertSee('Bank');

        $expectedHerd = [
            Animal::Rabbit->value => 1,
            Animal::Sheep->value => 0,
            Animal::Pig->value => 0,
            Animal::Cow->value => 0,
            Animal::Horse->value => 0,
            Animal::SmallDog->value => 0,
            Animal::BigDog->value => 0,
        ];

        $expectedBank = [
            Animal::Rabbit->value => 59,
            Animal::Sheep->value => 24,
            Animal::Pig->value => 20,
            Animal::Cow->value => 12,
            Animal::Horse->value => 6,
            Animal::SmallDog->value => 4,
            Animal::BigDog->value => 2,
        ];

        $html = $response->getContent();
        $this->assertIsString($html);

        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        $xpath = new \DOMXPath($document);

        $bankPanelNode = $xpath->query("//*[@data-test='bank-panel']")->item(0);
        $this->assertInstanceOf(\DOMElement::class, $bankPanelNode, 'Missing bank-panel element.');
        $bankDialogNode = $xpath->query("//*[@data-modal='bank-panel']")->item(0);
        $this->assertInstanceOf(\DOMElement::class, $bankDialogNode, 'Missing bank-panel dialog element.');

        foreach (Animal::cases() as $animal) {
            $herdNode = $xpath->query("//*[@data-test='player-herd-{$animal->value}']")->item(0);
            $this->assertNotNull($herdNode, "Missing player-herd-{$animal->value} element.");
            $this->assertStringContainsString($animal->label(), $herdNode->textContent);
            $this->assertMatchesRegularExpression('/\b'.$expectedHerd[$animal->value].'\b/', $herdNode->textContent);

            $bankNode = $xpath->query("//*[@data-test='bank-{$animal->value}']")->item(0);
            $this->assertNotNull($bankNode, "Missing bank-{$animal->value} element.");
            $this->assertStringContainsString($animal->label(), $bankNode->textContent);
            $this->assertMatchesRegularExpression('/\b'.$expectedBank[$animal->value].'\b/', $bankNode->textContent);
        }
    }
}

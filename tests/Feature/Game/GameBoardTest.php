<?php

namespace Tests\Feature\Game;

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
use Livewire\Livewire;
use Tests\TestCase;

class GameBoardTest extends TestCase
{
    use RefreshDatabase;

    public function test_board_splits_herd_into_farming_and_guard_sections_with_svg_icons(): void
    {
        [$user, $game] = $this->createGameForUser(GameState::initial([1]));

        $response = $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('Hodowla')
            ->assertSee('Ochrona')
            ->assertSee('viewBox="0 0 24 24"', escape: false);

        foreach (Animal::cases() as $animal) {
            $response->assertSee('data-test="player-herd-'.$animal->value.'"', escape: false);
            $response->assertSee('data-test="bank-'.$animal->value.'"', escape: false);
        }
    }

    public function test_board_shows_empty_trade_state_with_skip_button_on_turn_one(): void
    {
        [$user, $game] = $this->createGameForUser(GameState::initial([1]));

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('no-quick-trades-notice')
            ->assertSee('Przejdź do rzutu')
            ->assertSee('skip-to-roll-button')
            ->assertSee('skip-trade-button')
            ->assertDontSee('quick-trades-list');
    }

    public function test_board_shows_only_available_quick_trades_and_hides_zero_counts_in_give(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Rabbit, 5); // total: 6 rabbits

        [$user, $game] = $this->createGameForUser($state);

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('quick-trades-list')
            ->assertSee('quick-trade-6_rabbit_to_1_sheep')
            ->assertSee('quick-trade-6_rabbit_to_1_small_dog')
            ->assertDontSee('quick-trade-2_sheep_to_1_pig')
            ->assertDontSee('quick-trade-3_pig_to_1_cow')
            ->assertDontSee('quick-trade-1_cow_to_1_big_dog')
            ->assertDontSee('quick-trade-2_cow_to_1_horse')
            ->assertSee('data-test="give-animal-rabbit"', escape: false)
            ->assertDontSee('data-test="give-animal-sheep"', escape: false)
            ->assertDontSee('data-test="give-animal-cow"', escape: false);
    }

    public function test_board_executes_quick_trade_via_livewire_and_updates_phase(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Rabbit, 5); // total: 6 rabbits

        [$user, $game] = $this->createGameForUser($state);

        Livewire::actingAs($user)
            ->test('pages::games.show', ['game' => $game])
            ->call('quickTrade', '6_rabbit_to_1_sheep')
            ->assertSet('actionError', null)
            ->assertSee('roll-dice-button');

        $game->refresh();
        $updated = GameState::fromArray($game->state ?? []);

        $this->assertSame(TurnPhase::Roll, $game->phase);
        $this->assertSame(0, $updated->herdCount(1, Animal::Rabbit));
        $this->assertSame(1, $updated->herdCount(1, Animal::Sheep));
        $this->assertSame(60, $updated->bankCount(Animal::Rabbit));
        $this->assertSame(23, $updated->bankCount(Animal::Sheep));
    }

    public function test_board_rejects_unavailable_quick_trade_offer(): void
    {
        $initialState = GameState::initial([1]);
        [$user, $game] = $this->createGameForUser($initialState);

        Livewire::actingAs($user)
            ->test('pages::games.show', ['game' => $game])
            ->call('quickTrade', '2_cow_to_1_horse')
            ->assertSet('actionError', 'Ta szybka wymiana nie jest już dostępna.')
            ->assertSee('game-error-alert');

        $game->refresh();
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertEquals($initialState->toArray(), $game->state);
    }

    public function test_board_executes_custom_trade_via_livewire_and_handles_domain_error(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Cow, 1);

        [$user, $game] = $this->createGameForUser($state);

        // Invalid unbalanced trade keeps phase and sets actionError
        Livewire::actingAs($user)
            ->test('pages::games.show', ['game' => $game])
            ->call('submitTrade', ['cow' => 1], ['pig' => 1])
            ->assertSee('game-error-alert');

        $this->assertSame(TurnPhase::Trade, $game->fresh()->phase);

        // Disallowed mixed downgrade trade keeps phase and sets actionError
        Livewire::actingAs($user)
            ->test('pages::games.show', ['game' => $game])
            ->call('submitTrade', ['cow' => 1], ['pig' => 2, 'sheep' => 1, 'rabbit' => 6])
            ->assertSee('game-error-alert')
            ->assertSee('Rozmienienie w dół');

        $game->refresh();
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertEquals($state->toArray(), $game->state);

        // Valid single-step downgrade trade: 1 cow -> 3 pigs
        Livewire::actingAs($user)
            ->test('pages::games.show', ['game' => $game])
            ->call('submitTrade', ['cow' => 1], ['pig' => 3])
            ->assertSet('actionError', null)
            ->assertSee('roll-dice-button');

        $game->refresh();
        $updated = GameState::fromArray($game->state ?? []);

        $this->assertSame(TurnPhase::Roll, $game->phase);
        $this->assertSame(0, $updated->herdCount(1, Animal::Cow));
        $this->assertSame(3, $updated->herdCount(1, Animal::Pig));
        $this->assertSame(1, $updated->herdCount(1, Animal::Rabbit));
    }

    public function test_board_renders_downgrade_rules_metadata_and_warning_element(): void
    {
        [$user, $game] = $this->createGameForUser(GameState::initial([1]));

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('downgradeRules:', escape: false)
            ->assertSee('data-test="invalid-downgrade-warning"', escape: false);
    }

    public function test_board_executes_skip_trade_and_roll_via_livewire(): void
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

        [$user, $game] = $this->createGameForUser(GameState::initial([1]));

        Livewire::actingAs($user)
            ->test('pages::games.show', ['game' => $game])
            ->call('skipTrade')
            ->assertSet('actionError', null)
            ->assertSee('roll-dice-button')
            ->call('roll')
            ->assertSet('actionError', null)
            ->assertSee('last-roll-panel')
            ->assertSee('Przychówek: 1× Królik.');

        $game->refresh();
        $updated = GameState::fromArray($game->state ?? []);

        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertSame(2, $game->turn_count);
        $this->assertSame(2, $updated->herdCount(1, Animal::Rabbit));
    }

    public function test_board_displays_last_roll_with_summary_above_actions_even_in_trade_phase(): void
    {
        $state = GameState::initial([1]);
        $state->setLastRoll([
            'green' => 'wolf',
            'red' => 'fox',
            'seat' => 1,
            'turn' => 3,
        ]);
        $state->appendLog([
            'turn' => 3,
            'seat' => 1,
            'type' => 'roll',
            'summary' => 'Tura 3 (Miejsce 1): Rzut — Wilk / Lis. Brak zmian w stadzie.',
        ]);

        [$user, $game] = $this->createGameForUser($state, phase: TurnPhase::Trade, turnCount: 4);

        $html = $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('last-roll-panel')
            ->assertSee('Wilk')
            ->assertSee('Lis')
            ->assertSee('Tura 3 (Miejsce 1): Rzut — Wilk / Lis. Brak zmian w stadzie.')
            ->getContent();

        $this->assertIsString($html);
        $lastRollPos = strpos($html, 'data-test="last-roll-panel"');
        $actionPos = strpos($html, 'data-test="turn-action-panel"');
        $this->assertNotFalse($lastRollPos);
        $this->assertNotFalse($actionPos);
        $this->assertLessThan($actionPos, $lastRollPos);
    }

    public function test_board_executes_abandon_via_livewire_and_redirects_to_lobby(): void
    {
        [$user, $game] = $this->createGameForUser(GameState::initial([1]));

        Livewire::actingAs($user)
            ->test('pages::games.show', ['game' => $game])
            ->call('abandon')
            ->assertRedirect(route('lobby'));

        $this->assertSame(GameStatus::Abandoned, $game->fresh()->status);
        $this->assertSame(GameResult::Loss, $game->players()->firstOrFail()->result);
    }

    public function test_board_denies_access_to_non_participant_and_redirects_guest(): void
    {
        [, $game] = $this->createGameForUser(GameState::initial([1]));
        $stranger = User::factory()->create();

        $this->get(route('games.show', $game))
            ->assertRedirect(route('login'));

        $this->actingAs($stranger)
            ->get(route('games.show', $game))
            ->assertForbidden();
    }

    public function test_board_hides_actions_for_inactive_statuses_and_other_players_turn(): void
    {
        $inactiveCases = [
            [GameStatus::Waiting, 1, null],
            [GameStatus::Finished, 1, null],
            [GameStatus::Abandoned, 1, null],
            [GameStatus::InProgress, 2, null],
            [GameStatus::InProgress, 1, GameResult::Loss],
        ];

        foreach ($inactiveCases as [$status, $currentSeat, $result]) {
            [$user, $game] = $this->createGameForUser(
                state: GameState::initial([1]),
                status: $status,
                currentSeat: $currentSeat,
                playerResult: $result,
            );

            $this->actingAs($user)
                ->get(route('games.show', $game))
                ->assertOk()
                ->assertDontSee('turn-action-panel')
                ->assertDontSee('sticky-action-bar')
                ->assertDontSee('trade-form')
                ->assertDontSee('roll-dice-button');
        }
    }

    public function test_victory_modal_is_rendered_once_for_won_single_player_game(): void
    {
        [$user, $game] = $this->createGameForUser(
            state: GameState::initial([1]),
            status: GameStatus::Finished,
            playerResult: GameResult::Win,
        );

        $html = $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->getContent();

        $this->assertIsString($html);
        $this->assertSame(1, substr_count($html, 'data-test="victory-modal"'));
    }

    public function test_pvp_board_renders_opponents_bar_with_progress_dogs_and_active_turn_for_three_players(): void
    {
        $state = GameState::initial([1, 2, 3]);
        $state->transferFromBank(2, Animal::Sheep, 1);
        $state->transferFromBank(2, Animal::Pig, 1);
        $state->transferFromBank(2, Animal::SmallDog, 1);

        [$game, $users] = $this->createPvpGame($state, playerCount: 3, currentSeat: 2);

        $this->actingAs($users[0])
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('data-test="opponent-panel"', escape: false)
            ->assertSee('data-test="opponent-card-2"', escape: false)
            ->assertSee('data-test="opponent-card-3"', escape: false)
            ->assertDontSee('data-test="opponent-card-1"', escape: false)
            ->assertSee($users[1]->name)
            ->assertSee($users[2]->name)
            ->assertSee('data-test="opponent-progress-2"', escape: false)
            ->assertSee('3/5')
            ->assertSee('data-test="opponent-progress-3"', escape: false)
            ->assertSee('1/5')
            ->assertSee('data-test="opponent-dog-2-small_dog"', escape: false)
            ->assertDontSee('data-test="opponent-dog-2-big_dog"', escape: false)
            ->assertDontSee('data-test="opponent-dog-3-small_dog"', escape: false)
            ->assertSee('data-test="opponent-turn-badge-2"', escape: false)
            ->assertDontSee('data-test="opponent-turn-badge-3"', escape: false)
            ->assertSee('data-test="turn-banner"', escape: false)
            ->assertSee("Tura gracza: {$users[1]->name}");
    }

    public function test_pvp_turn_banner_shows_your_turn_for_active_player(): void
    {
        [$game, $users] = $this->createPvpGame(GameState::initial([1, 2, 3]), playerCount: 3, currentSeat: 1);

        $html = $this->actingAs($users[0])
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('data-test="turn-banner"', escape: false)
            ->assertSee('Twoja tura')
            ->assertDontSee('data-test="opponent-turn-badge-2"', escape: false)
            ->assertDontSee('data-test="opponent-turn-badge-3"', escape: false)
            ->getContent();

        $this->assertIsString($html);
        $bannerPos = strpos($html, 'data-test="turn-banner"');
        $actionPos = strpos($html, 'data-test="turn-action-panel"');
        $this->assertNotFalse($bannerPos);
        $this->assertNotFalse($actionPos);
        $this->assertLessThan($actionPos, $bannerPos);
    }

    public function test_pvp_board_marks_opponent_who_left_during_in_progress_game(): void
    {
        [$game, $users, $gamePlayers] = $this->createPvpGame(
            GameState::initial([1, 2, 3]),
            playerCount: 3,
            currentSeat: 1,
        );
        $gamePlayers[2]->update(['result' => GameResult::Loss]);

        $this->actingAs($users[0])
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('data-test="opponent-left-badge-3"', escape: false)
            ->assertSee('Opuścił')
            ->assertDontSee('data-test="opponent-turn-badge-3"', escape: false)
            ->assertDontSee('data-test="opponent-left-badge-2"', escape: false);

        // Once the game finishes normally, losing players are not labeled as left.
        $game->update(['status' => GameStatus::Finished]);
        $gamePlayers[0]->update(['result' => GameResult::Win]);
        $gamePlayers[1]->update(['result' => GameResult::Loss]);

        $this->actingAs($users[0])
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertDontSee('data-test="opponent-left-badge-2"', escape: false)
            ->assertDontSee('data-test="opponent-left-badge-3"', escape: false)
            ->assertDontSee('data-test="opponent-turn-badge-2"', escape: false);
    }

    public function test_pvp_board_renders_opponent_herd_modal_with_all_seven_species(): void
    {
        $state = GameState::initial([1, 2, 3]);
        $state->transferFromBank(2, Animal::Rabbit, 2); // total: 3
        $state->transferFromBank(2, Animal::Cow, 1);
        $state->transferFromBank(2, Animal::BigDog, 1);

        [$game, $users] = $this->createPvpGame($state, playerCount: 3, currentSeat: 1);

        $response = $this->actingAs($users[0])
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('data-test="opponent-herd-modal-2"', escape: false)
            ->assertSee('data-test="opponent-herd-modal-3"', escape: false)
            ->assertDontSee('data-test="opponent-herd-modal-1"', escape: false);

        $html = $response->getContent();
        $this->assertIsString($html);
        $this->assertSame(1, substr_count($html, 'data-test="opponent-herd-modal-2"'));
        $this->assertSame(1, substr_count($html, 'data-test="opponent-herd-modal-3"'));

        foreach (Animal::cases() as $animal) {
            $response->assertSee('data-test="opponent-herd-2-'.$animal->value.'"', escape: false);
            $response->assertSee('data-test="opponent-herd-3-'.$animal->value.'"', escape: false);

            $expectedSeatTwoCount = $state->herdCount(2, $animal);
            $this->assertMatchesRegularExpression(
                '/data-test="opponent-herd-2-'.preg_quote($animal->value, '/').'".*?<span class="text-sm font-bold tabular-nums text-zinc-900 dark:text-zinc-100">\s*'.$expectedSeatTwoCount.'\s*<\/span>/s',
                $html,
                "Expected seat 2 modal count for {$animal->value} to be {$expectedSeatTwoCount}.",
            );
        }
    }

    public function test_single_player_board_hides_opponents_bar_and_pvp_turn_banner(): void
    {
        [$user, $game] = $this->createGameForUser(GameState::initial([1]));

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertDontSee('data-test="opponent-panel"', escape: false)
            ->assertDontSee('data-test="turn-banner"', escape: false)
            ->assertDontSee('data-test="opponent-herd-modal-2"', escape: false);
    }

    /**
     * @return array{0: Game, 1: list<User>, 2: list<GamePlayer>}
     */
    private function createPvpGame(
        GameState $state,
        int $playerCount = 3,
        GameStatus $status = GameStatus::InProgress,
        TurnPhase $phase = TurnPhase::Trade,
        int $currentSeat = 1,
    ): array {
        /** @var list<User> $users */
        $users = User::factory()->count($playerCount)->create()->values()->all();
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => $status,
            'phase' => $phase,
            'turn_count' => 1,
            'current_seat' => $currentSeat,
            'state' => $state->toArray(),
        ]);

        $players = [];

        foreach ($users as $index => $user) {
            $players[] = GamePlayer::factory()->create([
                'game_id' => $game->id,
                'user_id' => $user->id,
                'seat' => $index + 1,
                'is_ai' => false,
                'result' => null,
            ]);
        }

        return [$game, $users, $players];
    }

    /**
     * @return array{0: User, 1: Game}
     */
    private function createGameForUser(
        GameState $state,
        GameStatus $status = GameStatus::InProgress,
        TurnPhase $phase = TurnPhase::Trade,
        int $currentSeat = 1,
        ?GameResult $playerResult = null,
        int $turnCount = 1,
    ): array {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => $status,
            'phase' => $phase,
            'turn_count' => $turnCount,
            'current_seat' => $currentSeat,
            'state' => $state->toArray(),
        ]);
        GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => $playerResult,
        ]);

        return [$user, $game];
    }
}

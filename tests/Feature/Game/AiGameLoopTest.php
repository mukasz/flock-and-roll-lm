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

class AiGameLoopTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array{green: DieFace, red: DieFace}>  $sequence
     */
    private function bindRollSequence(array $sequence): void
    {
        $this->app->instance(DiceRoller::class, new class($sequence) implements DiceRoller
        {
            private int $index = 0;

            /**
             * @param  list<array{green: DieFace, red: DieFace}>  $sequence
             */
            public function __construct(
                private readonly array $sequence,
            ) {}

            public function roll(): array
            {
                $roll = $this->sequence[$this->index] ?? $this->sequence[count($this->sequence) - 1];
                $this->index++;

                return $roll;
            }
        });
    }

    /**
     * @return array{game: Game, user: User, human: GamePlayer, bot: GamePlayer}
     */
    private function createAiGame(
        int $currentSeat = 1,
        TurnPhase $phase = TurnPhase::Trade,
        int $turnCount = 1,
        ?GameState $state = null,
    ): array {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Ai,
            'status' => GameStatus::InProgress,
            'phase' => $phase,
            'turn_count' => $turnCount,
            'current_seat' => $currentSeat,
            'state' => ($state ?? GameState::initial([1, 2]))->toArray(),
        ]);

        $human = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'is_ai' => false,
            'result' => null,
        ]);

        $bot = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => null,
            'seat' => 2,
            'is_ai' => true,
            'result' => null,
        ]);

        return [
            'game' => $game,
            'user' => $user,
            'human' => $human,
            'bot' => $bot,
        ];
    }

    public function test_ai_board_renders_bot_opponent_card_without_polling(): void
    {
        ['game' => $game, 'user' => $user] = $this->createAiGame();

        $response = $this->actingAs($user)
            ->get(route('games.show', $game));

        $response->assertOk()
            ->assertSee('data-test="opponent-card-2"', false)
            ->assertSee('Bot 2')
            ->assertDontSee('wire:poll', false);
    }

    public function test_human_turn_automatically_triggers_bot_turn_and_returns_turn_to_human(): void
    {
        $this->bindRollSequence([
            ['green' => DieFace::Rabbit, 'red' => DieFace::Sheep],
            ['green' => DieFace::Rabbit, 'red' => DieFace::Rabbit],
        ]);

        ['game' => $game, 'user' => $user] = $this->createAiGame(currentSeat: 1, phase: TurnPhase::Trade, turnCount: 1);

        $this->actingAs($user);

        Livewire::test('pages::games.show', ['game' => $game])
            ->call('skipTrade')
            ->call('roll')
            ->assertSee('data-test="last-roll-panel"', false);

        $freshGame = $game->fresh();
        $freshState = GameState::fromArray($freshGame->state ?? []);

        $this->assertSame(GameStatus::InProgress, $freshGame->status);
        $this->assertSame(1, $freshGame->current_seat);
        $this->assertSame(TurnPhase::Trade, $freshGame->phase);
        $this->assertSame(2, $freshGame->turn_count);
        $this->assertSame(2, $freshGame->state['last_roll']['seat'] ?? null);
        $this->assertSame(2, $freshState->herdCount(1, Animal::Rabbit));
        $this->assertSame(2, $freshState->herdCount(2, Animal::Rabbit));
    }

    public function test_ai_game_ends_with_victory_modal_when_human_wins_without_bot_rolling(): void
    {
        $this->bindRollSequence([
            ['green' => DieFace::Horse, 'red' => DieFace::Horse],
            ['green' => DieFace::Rabbit, 'red' => DieFace::Rabbit],
        ]);

        $initial = GameState::initial([1, 2]);
        $initial->transferFromBank(1, Animal::Sheep, 1);
        $initial->transferFromBank(1, Animal::Pig, 1);
        $initial->transferFromBank(1, Animal::Cow, 1);

        ['game' => $game, 'user' => $user, 'human' => $human, 'bot' => $bot] = $this->createAiGame(
            currentSeat: 1,
            phase: TurnPhase::Roll,
            turnCount: 3,
            state: $initial,
        );

        $this->actingAs($user);

        Livewire::test('pages::games.show', ['game' => $game])
            ->call('roll')
            ->assertSee('data-test="victory-modal"', false)
            ->assertSee('Gratulacje! Wygrałeś!');

        $freshGame = $game->fresh();
        $this->assertSame(GameStatus::Finished, $freshGame->status);
        $this->assertSame(GameResult::Win, $human->fresh()->result);
        $this->assertSame(GameResult::Loss, $bot->fresh()->result);
        $this->assertSame(1, $freshGame->state['last_roll']['seat'] ?? null);
    }

    public function test_ai_game_ends_with_defeat_modal_when_bot_wins_on_auto_turn(): void
    {
        $this->bindRollSequence([
            ['green' => DieFace::Rabbit, 'red' => DieFace::Rabbit],
            ['green' => DieFace::Horse, 'red' => DieFace::Horse],
        ]);

        $initial = GameState::initial([1, 2]);
        $initial->transferFromBank(2, Animal::Sheep, 1);
        $initial->transferFromBank(2, Animal::Pig, 1);
        $initial->transferFromBank(2, Animal::Cow, 1);

        ['game' => $game, 'user' => $user, 'human' => $human, 'bot' => $bot] = $this->createAiGame(
            currentSeat: 1,
            phase: TurnPhase::Roll,
            turnCount: 4,
            state: $initial,
        );

        $this->actingAs($user);

        Livewire::test('pages::games.show', ['game' => $game])
            ->call('roll')
            ->assertSee('data-test="victory-modal"', false)
            ->assertSee('Wygrał gracz: Bot 2');

        $freshGame = $game->fresh();
        $this->assertSame(GameStatus::Finished, $freshGame->status);
        $this->assertSame(GameResult::Loss, $human->fresh()->result);
        $this->assertSame(GameResult::Win, $bot->fresh()->result);
        $this->assertSame(2, $freshGame->state['last_roll']['seat'] ?? null);
    }

    public function test_reloading_ai_board_on_bot_turn_automatically_executes_bot_turn(): void
    {
        $this->bindRollSequence([
            ['green' => DieFace::Rabbit, 'red' => DieFace::Rabbit],
        ]);

        ['game' => $game, 'user' => $user] = $this->createAiGame(currentSeat: 2, phase: TurnPhase::Trade, turnCount: 1);

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertSee('data-test="last-roll-panel"', false);

        $freshGame = $game->fresh();
        $freshState = GameState::fromArray($freshGame->state ?? []);

        $this->assertSame(GameStatus::InProgress, $freshGame->status);
        $this->assertSame(1, $freshGame->current_seat);
        $this->assertSame(TurnPhase::Trade, $freshGame->phase);
        $this->assertSame(2, $freshGame->turn_count);
        $this->assertSame(2, $freshGame->state['last_roll']['seat'] ?? null);
        $this->assertSame(2, $freshState->herdCount(2, Animal::Rabbit));
    }

    public function test_roll_error_does_not_trigger_bot_turn(): void
    {
        $this->bindRollSequence([
            ['green' => DieFace::Rabbit, 'red' => DieFace::Rabbit],
        ]);

        ['game' => $game, 'user' => $user] = $this->createAiGame(currentSeat: 1, phase: TurnPhase::Roll, turnCount: 1);

        $this->actingAs($user);

        $component = Livewire::test('pages::games.show', ['game' => $game]);

        // Simulate the turn switching to the bot before a stale roll request arrives.
        $game->update([
            'current_seat' => 2,
            'phase' => TurnPhase::Trade,
        ]);

        $component->call('roll')
            ->assertSet('actionError', fn (?string $error): bool => is_string($error) && $error !== '');

        $freshGame = $game->fresh();
        $this->assertSame(2, $freshGame->current_seat);
        $this->assertSame(TurnPhase::Trade, $freshGame->phase);
        $this->assertSame(1, $freshGame->turn_count);
        $this->assertNull($freshGame->state['last_roll'] ?? null);
    }

    public function test_non_participant_gets_403_and_guest_redirects_to_login_on_ai_game(): void
    {
        ['game' => $game] = $this->createAiGame();
        $stranger = User::factory()->create();

        $this->get(route('games.show', $game))
            ->assertRedirect(route('login'));

        $this->actingAs($stranger)
            ->get(route('games.show', $game))
            ->assertForbidden();
    }
}

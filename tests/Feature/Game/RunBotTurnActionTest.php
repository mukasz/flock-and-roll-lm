<?php

namespace Tests\Feature\Game;

use App\Domain\Game\Actions\RunBotTurnAction;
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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RunBotTurnActionTest extends TestCase
{
    use RefreshDatabase;

    private function bindFixedRoll(DieFace $green, DieFace $red): void
    {
        $this->app->bind(DiceRoller::class, static fn (): DiceRoller => new class($green, $red) implements DiceRoller
        {
            public function __construct(
                private readonly DieFace $green,
                private readonly DieFace $red,
            ) {}

            public function roll(): array
            {
                return [
                    'green' => $this->green,
                    'red' => $this->red,
                ];
            }
        });
    }

    /**
     * @return array{game: Game, user: User, human: GamePlayer, bot: GamePlayer}
     */
    private function createAiGame(
        GameStatus $status = GameStatus::InProgress,
        int $currentSeat = 2,
        TurnPhase $phase = TurnPhase::Trade,
        int $turnCount = 1,
        ?GameState $state = null,
    ): array {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Ai,
            'status' => $status,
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

    public function test_bot_executes_skip_trade_and_roll_and_returns_turn_to_human(): void
    {
        $this->bindFixedRoll(DieFace::Rabbit, DieFace::Rabbit);
        ['game' => $game, 'user' => $user] = $this->createAiGame(currentSeat: 2, phase: TurnPhase::Trade, turnCount: 1);

        $executed = app(RunBotTurnAction::class)->execute($game, $user);

        $this->assertTrue($executed);

        $freshGame = $game->fresh();
        $freshState = GameState::fromArray($freshGame->state ?? []);

        $this->assertSame(GameStatus::InProgress, $freshGame->status);
        $this->assertSame(1, $freshGame->current_seat);
        $this->assertSame(TurnPhase::Trade, $freshGame->phase);
        $this->assertSame(2, $freshGame->turn_count);
        $this->assertSame(2, $freshState->herdCount(2, Animal::Rabbit));
        $this->assertSame(Animal::Rabbit->bankLimit() - 3, $freshState->bankCount(Animal::Rabbit));

        $lastRoll = $freshGame->state['last_roll'] ?? null;
        $this->assertIsArray($lastRoll);
        $this->assertSame(DieFace::Rabbit->value, $lastRoll['green']);
        $this->assertSame(DieFace::Rabbit->value, $lastRoll['red']);
        $this->assertSame(2, $lastRoll['seat']);
        $this->assertSame(1, $lastRoll['turn']);

        $log = $freshState->log();
        $this->assertNotEmpty($log);
        $this->assertSame('roll', $log[count($log) - 1]['type']);
        $this->assertSame(2, $log[count($log) - 1]['seat']);
    }

    public function test_bot_can_win_on_its_roll_and_finish_game(): void
    {
        $this->bindFixedRoll(DieFace::Horse, DieFace::Horse);

        $state = GameState::initial([1, 2]);
        $state->transferFromBank(2, Animal::Sheep, 1);
        $state->transferFromBank(2, Animal::Pig, 1);
        $state->transferFromBank(2, Animal::Cow, 1);

        ['game' => $game, 'user' => $user, 'human' => $human, 'bot' => $bot] = $this->createAiGame(
            currentSeat: 2,
            phase: TurnPhase::Trade,
            turnCount: 5,
            state: $state,
        );

        $executed = app(RunBotTurnAction::class)->execute($game, $user);

        $this->assertTrue($executed);

        $freshGame = $game->fresh();
        $freshState = GameState::fromArray($freshGame->state ?? []);

        $this->assertSame(GameStatus::Finished, $freshGame->status);
        $this->assertSame(GameResult::Win, $bot->fresh()->result);
        $this->assertSame(GameResult::Loss, $human->fresh()->result);
        $this->assertSame(1, $freshState->herdCount(2, Animal::Horse));

        $log = $freshState->log();
        $this->assertSame('win', $log[count($log) - 1]['type']);
        $this->assertSame(2, $log[count($log) - 1]['seat']);
    }

    public function test_run_bot_turn_returns_false_when_it_is_human_turn(): void
    {
        ['game' => $game, 'user' => $user] = $this->createAiGame(currentSeat: 1, phase: TurnPhase::Trade, turnCount: 1);
        $initialState = $game->state;

        $executed = app(RunBotTurnAction::class)->execute($game, $user);

        $this->assertFalse($executed);

        $freshGame = $game->fresh();
        $this->assertSame(1, $freshGame->current_seat);
        $this->assertSame(TurnPhase::Trade, $freshGame->phase);
        $this->assertSame(1, $freshGame->turn_count);
        $this->assertEquals($initialState, $freshGame->state);
    }

    public function test_run_bot_turn_returns_false_for_inactive_statuses(): void
    {
        foreach ([GameStatus::Waiting, GameStatus::Finished, GameStatus::Abandoned] as $status) {
            ['game' => $game, 'user' => $user, 'human' => $human, 'bot' => $bot] = $this->createAiGame(
                status: $status,
                currentSeat: 2,
                phase: TurnPhase::Trade,
                turnCount: 2,
            );
            $initialState = $game->state;

            $executed = app(RunBotTurnAction::class)->execute($game, $user);

            $this->assertFalse($executed);
            $this->assertSame($status, $game->fresh()->status);
            $this->assertEquals($initialState, $game->fresh()->state);
            $this->assertNull($human->fresh()->result);
            $this->assertNull($bot->fresh()->result);
        }
    }

    public function test_run_bot_turn_returns_false_for_non_ai_game_mode(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Pvp,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 1,
            'current_seat' => 2,
            'state' => GameState::initial([1, 2])->toArray(),
        ]);

        GamePlayer::factory()->create(['game_id' => $game->id, 'user_id' => $user->id, 'seat' => 1, 'is_ai' => false]);
        GamePlayer::factory()->create(['game_id' => $game->id, 'user_id' => $otherUser->id, 'seat' => 2, 'is_ai' => false]);

        $initialState = $game->state;

        $executed = app(RunBotTurnAction::class)->execute($game, $user);

        $this->assertFalse($executed);
        $this->assertSame(2, $game->fresh()->current_seat);
        $this->assertEquals($initialState, $game->fresh()->state);
    }

    public function test_run_bot_turn_throws_authorization_exception_for_non_participant(): void
    {
        $stranger = User::factory()->create();
        ['game' => $game] = $this->createAiGame(currentSeat: 2, phase: TurnPhase::Trade);

        $this->expectException(AuthorizationException::class);

        app(RunBotTurnAction::class)->execute($game, $stranger);
    }

    public function test_bot_turn_preserves_animal_pool_invariants_with_predators_and_breeding(): void
    {
        $this->bindFixedRoll(DieFace::Wolf, DieFace::Rabbit);

        $state = GameState::initial([1, 2]);
        $state->transferFromBank(2, Animal::Sheep, 2);
        $state->transferFromBank(2, Animal::Pig, 1);

        ['game' => $game, 'user' => $user] = $this->createAiGame(
            currentSeat: 2,
            phase: TurnPhase::Trade,
            turnCount: 3,
            state: $state,
        );

        $executed = app(RunBotTurnAction::class)->execute($game, $user);

        $this->assertTrue($executed);

        $freshState = GameState::fromArray($game->fresh()->state ?? []);

        // Breeding runs before predator: 1 owned rabbit + 1 rolled rabbit => +1 rabbit (2 total).
        // Wolf removes sheep and pig (no big dog), leaving rabbits intact.
        $this->assertSame(2, $freshState->herdCount(2, Animal::Rabbit));
        $this->assertSame(0, $freshState->herdCount(2, Animal::Sheep));
        $this->assertSame(0, $freshState->herdCount(2, Animal::Pig));

        foreach (Animal::cases() as $animal) {
            $total = $freshState->bankCount($animal)
                + $freshState->herdCount(1, $animal)
                + $freshState->herdCount(2, $animal);

            $this->assertSame($animal->bankLimit(), $total, "Pool invariant broken for {$animal->value}");
        }
    }
}

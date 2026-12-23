<?php

namespace Tests\Feature\Game;

use App\Domain\Game\Actions\AbandonGameAction;
use App\Domain\Game\Actions\AdvancePhaseAction;
use App\Domain\Game\Actions\CreateGameAction;
use App\Domain\Game\Actions\JoinGameAction;
use App\Domain\Game\Actions\StartGameAction;
use App\Domain\Game\Contracts\DiceRoller;
use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\DieFace;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Exceptions\CannotAdvancePhaseException;
use App\Domain\Game\Exceptions\CannotJoinGameException;
use App\Domain\Game\Exceptions\CannotStartGameException;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PvpConcurrencyAndE2eTest extends TestCase
{
    use RefreshDatabase;

    public function test_joining_last_seat_blocks_concurrent_sixth_player_and_preserves_invariants(): void
    {
        $host = User::factory()->create();
        $game = app(CreateGameAction::class)->execute($host, GameMode::Pvp);

        $joinAction = app(JoinGameAction::class);

        for ($i = 2; $i <= 4; $i++) {
            $joinAction->execute($game->code, User::factory()->create());
        }

        // Fifth player occupies the last free seat.
        $fifthPlayer = User::factory()->create();
        $joinAction->execute($game->code, $fifthPlayer);

        $game->refresh();
        $logCountBeforeRejectedJoin = count(GameState::fromArray($game->state ?? [])->log());

        // Sixth player races for the already-taken last seat.
        $sixthPlayer = User::factory()->create();

        try {
            $joinAction->execute($game->code, $sixthPlayer);
            $this->fail('Expected CannotJoinGameException when room is already full.');
        } catch (CannotJoinGameException $exception) {
            $this->assertStringContainsString('5', $exception->getMessage());
        }

        $game->refresh();
        $seats = $game->players()->orderBy('seat')->pluck('seat')->all();
        $state = GameState::fromArray($game->state ?? []);

        $this->assertSame([1, 2, 3, 4, 5], $seats);
        $this->assertSame($logCountBeforeRejectedJoin, count($state->log()));
        $this->assertAnimalPoolInvariant($state, $seats);
    }

    public function test_double_start_game_action_with_stale_model_rejects_second_call(): void
    {
        $host = User::factory()->create();
        $guest = User::factory()->create();

        $created = app(CreateGameAction::class)->execute($host, GameMode::Pvp);
        app(JoinGameAction::class)->execute($created->code, $guest);

        // Simulate two concurrent requests loading the Waiting room before locking.
        $firstHandle = Game::query()->findOrFail($created->id);
        $staleHandle = Game::query()->findOrFail($created->id);

        $startAction = app(StartGameAction::class);
        $startAction->execute($firstHandle, $host);

        try {
            $startAction->execute($staleHandle, $host);
            $this->fail('Expected CannotStartGameException on duplicate start attempt.');
        } catch (CannotStartGameException $exception) {
            $this->assertStringContainsString(GameStatus::InProgress->label(), $exception->getMessage());
        }

        $fresh = Game::query()->findOrFail($created->id);
        $state = GameState::fromArray($fresh->state ?? []);
        $startLogs = array_values(array_filter(
            $state->log(),
            static fn (array $entry): bool => ($entry['type'] ?? null) === 'start',
        ));

        $this->assertSame(GameStatus::InProgress, $fresh->status);
        $this->assertSame(1, $fresh->turn_count);
        $this->assertSame(1, $fresh->current_seat);
        $this->assertSame(TurnPhase::Trade, $fresh->phase);
        $this->assertCount(1, $startLogs);
    }

    public function test_player_who_left_in_progress_game_cannot_trade_or_roll(): void
    {
        $host = User::factory()->create();
        $leavingUser = User::factory()->create();
        $thirdUser = User::factory()->create();

        $game = app(CreateGameAction::class)->execute($host, GameMode::Pvp);
        app(JoinGameAction::class)->execute($game->code, $leavingUser);
        app(JoinGameAction::class)->execute($game->code, $thirdUser);
        app(StartGameAction::class)->execute($game, $host);

        $staleTradeGame = Game::query()->findOrFail($game->id);
        $advanceAction = app(AdvancePhaseAction::class);

        // Pass seat 1's turn to seat 2 (leavingUser).
        $advanceAction->execute($game, $host, ['skip' => true]);
        $this->bindDiceSequence([['green' => DieFace::Rabbit, 'red' => DieFace::Sheep]]);
        $advanceAction->execute($game, $host);

        $game->refresh();
        $this->assertSame(2, $game->current_seat);
        $this->assertSame(TurnPhase::Trade, $game->phase);

        // Leaving player abandons on their turn.
        app(AbandonGameAction::class)->execute($game, $leavingUser);

        $gameAfterAbandon = Game::query()->findOrFail($game->id);
        $stateBeforeRejected = $gameAfterAbandon->state;

        // Attempt trade and skip using stale and fresh game models.
        foreach ([['give' => ['rabbit' => 6], 'receive' => ['sheep' => 1]], ['skip' => true]] as $payload) {
            try {
                $advanceAction->execute($staleTradeGame, $leavingUser, $payload);
                $this->fail('Expected CannotAdvancePhaseException for player who left (trade phase).');
            } catch (CannotAdvancePhaseException $exception) {
                $this->assertSame(CannotAdvancePhaseException::playerAlreadyFinished()->getMessage(), $exception->getMessage());
            }
        }

        // Advance game to Roll phase for active seat 3, then verify leaving player still cannot roll.
        $advanceAction->execute($gameAfterAbandon, $thirdUser, ['skip' => true]);
        $gameInRoll = Game::query()->findOrFail($game->id);
        $this->assertSame(TurnPhase::Roll, $gameInRoll->phase);
        $stateBeforeRejectedRoll = $gameInRoll->state;

        try {
            $advanceAction->execute($gameInRoll, $leavingUser);
            $this->fail('Expected CannotAdvancePhaseException for player who left (roll phase).');
        } catch (CannotAdvancePhaseException $exception) {
            $this->assertSame(CannotAdvancePhaseException::playerAlreadyFinished()->getMessage(), $exception->getMessage());
        }

        $this->assertSame($stateBeforeRejectedRoll, $gameInRoll->fresh()->state);
        $this->assertNotSame($stateBeforeRejected, $stateBeforeRejectedRoll);
    }

    public function test_actions_are_rejected_after_pvp_game_finishes_even_with_stale_game_model(): void
    {
        $host = User::factory()->create();
        $opponent = User::factory()->create();

        $game = app(CreateGameAction::class)->execute($host, GameMode::Pvp);
        app(JoinGameAction::class)->execute($game->code, $opponent);
        app(StartGameAction::class)->execute($game, $host);

        // Give host a winning herd except Sheep (has 7 Rabbits so 1 remains after trading 6 for 1 Sheep).
        $state = GameState::fromArray($game->fresh()->state ?? []);
        $state->transferFromBank(1, Animal::Rabbit, 6);
        $state->transferFromBank(1, Animal::Pig, 1);
        $state->transferFromBank(1, Animal::Cow, 1);
        $state->transferFromBank(1, Animal::Horse, 1);
        $game->update(['state' => $state->toArray()]);

        $staleGame = Game::query()->findOrFail($game->id);
        $advanceAction = app(AdvancePhaseAction::class);

        // Host wins by completing the herd via trade.
        $advanceAction->execute($game, $host, [
            'give' => ['rabbit' => 6],
            'receive' => ['sheep' => 1],
        ]);

        $finishedGame = Game::query()->findOrFail($game->id);
        $this->assertSame(GameStatus::Finished, $finishedGame->status);

        $stateSnapshot = $finishedGame->state;
        $hostPlayer = GamePlayer::query()->where('game_id', $game->id)->where('user_id', $host->id)->firstOrFail();
        $opponentPlayer = GamePlayer::query()->where('game_id', $game->id)->where('user_id', $opponent->id)->firstOrFail();

        $this->assertSame(GameResult::Win, $hostPlayer->result);
        $this->assertSame(GameResult::Loss, $opponentPlayer->result);

        foreach ([$host, $opponent] as $user) {
            foreach ([['skip' => true], []] as $payload) {
                try {
                    $advanceAction->execute($staleGame, $user, $payload);
                    $this->fail('Expected CannotAdvancePhaseException after game finished.');
                } catch (CannotAdvancePhaseException $exception) {
                    $this->assertStringContainsString(GameStatus::Finished->value, $exception->getMessage());
                }
            }
        }

        $this->assertSame($stateSnapshot, $finishedGame->fresh()->state);
        $this->assertSame(GameResult::Win, $hostPlayer->fresh()->result);
        $this->assertSame(GameResult::Loss, $opponentPlayer->fresh()->result);
    }

    public function test_player_cannot_act_out_of_turn_in_pvp_game(): void
    {
        $host = User::factory()->create();
        $guest = User::factory()->create();

        $game = app(CreateGameAction::class)->execute($host, GameMode::Pvp);
        app(JoinGameAction::class)->execute($game->code, $guest);
        app(StartGameAction::class)->execute($game, $host);

        $stateBefore = $game->fresh()->state;
        $advanceAction = app(AdvancePhaseAction::class);

        // Seat 2 tries to act during seat 1's Trade phase.
        try {
            $advanceAction->execute($game, $guest, ['skip' => true]);
            $this->fail('Expected CannotAdvancePhaseException for out-of-turn trade.');
        } catch (CannotAdvancePhaseException $exception) {
            $this->assertSame(CannotAdvancePhaseException::notPlayerTurn()->getMessage(), $exception->getMessage());
        }

        // Host skips trade so game enters Roll phase for seat 1.
        $advanceAction->execute($game, $host, ['skip' => true]);
        $stateInRoll = $game->fresh()->state;

        // Seat 2 tries to roll during seat 1's Roll phase.
        try {
            $advanceAction->execute($game, $guest);
            $this->fail('Expected CannotAdvancePhaseException for out-of-turn roll.');
        } catch (CannotAdvancePhaseException $exception) {
            $this->assertSame(CannotAdvancePhaseException::notPlayerTurn()->getMessage(), $exception->getMessage());
        }

        $this->assertNotSame($stateBefore, $stateInRoll);
        $this->assertSame($stateInRoll, $game->fresh()->state);
    }

    public function test_full_pvp_end_to_end_scenario(): void
    {
        $this->bindDiceSequence([
            // Seat 1 roll (turn 1): Rabbit + Rabbit -> breeds Rabbits
            ['green' => DieFace::Rabbit, 'red' => DieFace::Rabbit],
            // Seat 2 roll (turn 1): Sheep + Fox -> Fox attack without small dog
            ['green' => DieFace::Sheep, 'red' => DieFace::Fox],
            // Seat 3 roll (turn 1): Pig + Rabbit
            ['green' => DieFace::Pig, 'red' => DieFace::Rabbit],
            // Seat 4 roll (turn 1): Wolf + Rabbit -> Wolf attack without big dog
            ['green' => DieFace::Wolf, 'red' => DieFace::Rabbit],
        ]);

        $host = User::factory()->create();
        $player2 = User::factory()->create();
        $player3 = User::factory()->create();
        $player4 = User::factory()->create();

        // 1. Create room and join 3 more players (4/5).
        $game = app(CreateGameAction::class)->execute($host, GameMode::Pvp);
        $joinAction = app(JoinGameAction::class);
        $joinAction->execute($game->code, $player2);
        $joinAction->execute($game->code, $player3);
        $joinAction->execute($game->code, $player4);

        // 2. Host starts the game.
        app(StartGameAction::class)->execute($game, $host);
        $game->refresh();

        $this->assertSame(GameStatus::InProgress, $game->status);
        $this->assertSame(1, $game->turn_count);
        $this->assertSame(1, $game->current_seat);
        $this->assertSame(TurnPhase::Trade, $game->phase);

        $advanceAction = app(AdvancePhaseAction::class);

        // 3. Round 1: all 4 players act (includes fox attack on seat 2 and wolf attack on seat 4).
        $advanceAction->execute($game, $host, ['skip' => true]);
        $advanceAction->execute($game, $host);

        $advanceAction->execute($game, $player2, ['skip' => true]);
        $advanceAction->execute($game, $player2);

        $advanceAction->execute($game, $player3, ['skip' => true]);
        $advanceAction->execute($game, $player3);

        $advanceAction->execute($game, $player4, ['skip' => true]);
        $advanceAction->execute($game, $player4);

        $game->refresh();
        $this->assertSame(2, $game->turn_count);
        $this->assertSame(1, $game->current_seat);

        // 4. Seat 2 leaves the in-progress match -> animals return to bank, result = Loss.
        app(AbandonGameAction::class)->execute($game, $player2);
        $player2Record = GamePlayer::query()->where('game_id', $game->id)->where('user_id', $player2->id)->firstOrFail();
        $this->assertSame(GameResult::Loss, $player2Record->result);

        // 5. Prepare a valid trade for seat 1 (host) on turn 2: give 6 rabbits -> receive 1 sheep to win.
        $state = GameState::fromArray($game->fresh()->state ?? []);
        $neededRabbits = max(0, 7 - $state->herdCount(1, Animal::Rabbit));
        if ($neededRabbits > 0) {
            $state->transferFromBank(1, Animal::Rabbit, $neededRabbits);
        }
        foreach ([Animal::Pig, Animal::Cow, Animal::Horse] as $animal) {
            if ($state->herdCount(1, $animal) < 1) {
                $state->transferFromBank(1, $animal, 1);
            }
        }
        if ($state->herdCount(1, Animal::Sheep) > 0) {
            $state->transferToBank(1, Animal::Sheep, $state->herdCount(1, Animal::Sheep));
        }
        $game->update(['state' => $state->toArray()]);

        $advanceAction->execute($game, $host, [
            'give' => ['rabbit' => 6],
            'receive' => ['sheep' => 1],
        ]);

        // 6. Verify finished state, player results, log types, and animal pool invariants.
        $game->refresh();
        $finalState = GameState::fromArray($game->state ?? []);
        $logTypes = array_values(array_unique(array_column($finalState->log(), 'type')));

        $this->assertSame(GameStatus::Finished, $game->status);
        $this->assertSame(
            GameResult::Win,
            GamePlayer::query()->where('game_id', $game->id)->where('user_id', $host->id)->firstOrFail()->result,
        );
        $this->assertSame(
            GameResult::Loss,
            GamePlayer::query()->where('game_id', $game->id)->where('user_id', $player2->id)->firstOrFail()->result,
        );
        $this->assertSame(
            GameResult::Loss,
            GamePlayer::query()->where('game_id', $game->id)->where('user_id', $player3->id)->firstOrFail()->result,
        );
        $this->assertSame(
            GameResult::Loss,
            GamePlayer::query()->where('game_id', $game->id)->where('user_id', $player4->id)->firstOrFail()->result,
        );

        foreach (['join', 'start', 'trade', 'roll', 'abandon', 'win'] as $expectedType) {
            $this->assertContains($expectedType, $logTypes, "Expected log entry type '{$expectedType}' to be recorded.");
        }

        $rollLogsBySeat = [];
        foreach ($finalState->log() as $entry) {
            if (($entry['type'] ?? null) === 'roll' && isset($entry['seat'])) {
                $rollLogsBySeat[(int) $entry['seat']] = $entry;
            }
        }

        $this->assertSame(DieFace::Fox->value, $rollLogsBySeat[2]['red'] ?? null);
        $this->assertSame(DieFace::Wolf->value, $rollLogsBySeat[4]['green'] ?? null);

        $this->assertAnimalPoolInvariant($finalState, [1, 3, 4]);
    }

    /**
     * Bind a deterministic sequence of dice rolls into the container.
     *
     * @param  list<array{green: DieFace, red: DieFace}>  $sequence
     */
    private function bindDiceSequence(array $sequence): void
    {
        $this->app->instance(DiceRoller::class, new class($sequence) implements DiceRoller
        {
            private int $index = 0;

            /**
             * @param  list<array{green: DieFace, red: DieFace}>  $sequence
             */
            public function __construct(private readonly array $sequence) {}

            public function roll(): array
            {
                $roll = $this->sequence[$this->index] ?? $this->sequence[array_key_last($this->sequence)];
                $this->index++;

                return $roll;
            }
        });
    }

    /**
     * Assert that every animal species obeys bank + all active seats == bankLimit().
     *
     * @param  list<int>  $activeSeats
     */
    private function assertAnimalPoolInvariant(GameState $state, array $activeSeats): void
    {
        foreach (Animal::cases() as $animal) {
            $total = $state->bankCount($animal);

            foreach ($activeSeats as $seat) {
                $total += $state->herdCount($seat, $animal);
            }

            $this->assertSame(
                $animal->bankLimit(),
                $total,
                "Pool invariant violated for {$animal->value}.",
            );
        }
    }
}

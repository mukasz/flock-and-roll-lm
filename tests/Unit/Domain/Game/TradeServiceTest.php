<?php

namespace Tests\Unit\Domain\Game;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Exceptions\CannotAdvancePhaseException;
use App\Domain\Game\Exceptions\InsufficientAnimalsException;
use App\Domain\Game\Exceptions\InvalidTradeException;
use App\Domain\Game\Services\TradeService;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TradeServiceTest extends TestCase
{
    use RefreshDatabase;

    private TradeService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new TradeService;
    }

    public function test_upgrade_trade_moves_animals_between_herd_and_bank_and_advances_phase(): void
    {
        $cases = [
            [['rabbit' => 6], ['sheep' => 1], ['rabbit' => 6]],
            [['sheep' => 2], ['pig' => 1], ['sheep' => 2]],
            [['pig' => 3], ['cow' => 1], ['pig' => 3]],
            [['cow' => 2], ['horse' => 1], ['cow' => 2]],
            [['sheep' => 1], ['small_dog' => 1], ['sheep' => 1]],
            [['cow' => 1], ['big_dog' => 1], ['cow' => 1]],
        ];

        foreach ($cases as [$give, $receive, $startingHerd]) {
            [$game, $player] = $this->createGameWithHerd($startingHerd);

            $result = $this->service->trade($game, $player, $give, $receive);

            $game->refresh();
            $state = GameState::fromArray($game->state ?? []);

            $this->assertFalse($result['skipped']);
            $this->assertSame($give, $result['give']);
            $this->assertSame($receive, $result['receive']);
            $this->assertSame(TurnPhase::Roll, $game->phase);

            foreach ($give as $animalValue => $amount) {
                $animal = Animal::from($animalValue);
                $this->assertSame(0, $state->herdCount(1, $animal));
                $this->assertSame($animal->bankLimit(), $state->bankCount($animal));
            }

            foreach ($receive as $animalValue => $amount) {
                $animal = Animal::from($animalValue);
                $this->assertSame($amount, $state->herdCount(1, $animal));
                $this->assertSame($animal->bankLimit() - $amount, $state->bankCount($animal));
            }

            $this->assertPoolInvariants($state);
        }
    }

    public function test_single_step_downgrade_trade_accepts_only_canonical_farm_pairs(): void
    {
        $cases = [
            [['horse' => 1], ['cow' => 2], ['horse' => 1]],
            [['cow' => 1], ['pig' => 3], ['cow' => 1]],
            [['pig' => 1], ['sheep' => 2], ['pig' => 1]],
            [['sheep' => 1], ['rabbit' => 6], ['sheep' => 1]],
        ];

        foreach ($cases as [$give, $receive, $startingHerd]) {
            [$game, $player] = $this->createGameWithHerd($startingHerd);

            $result = $this->service->trade($game, $player, $give, $receive);

            $game->refresh();
            $state = GameState::fromArray($game->state ?? []);

            $this->assertFalse($result['skipped']);
            $this->assertSame($give, $result['give']);
            $this->assertSame($receive, $result['receive']);
            $this->assertSame(TurnPhase::Roll, $game->phase);

            foreach ($give as $animalValue => $amount) {
                $animal = Animal::from($animalValue);
                $this->assertSame(0, $state->herdCount(1, $animal));
                $this->assertSame($animal->bankLimit(), $state->bankCount($animal));
            }

            foreach ($receive as $animalValue => $amount) {
                $animal = Animal::from($animalValue);
                $this->assertSame($amount, $state->herdCount(1, $animal));
                $this->assertSame($animal->bankLimit() - $amount, $state->bankCount($animal));
            }

            $this->assertPoolInvariants($state);
        }
    }

    public function test_downgrade_trade_rejects_skipped_levels(): void
    {
        $cases = [
            [['cow' => 1], ['sheep' => 6], ['cow' => 1]],
            [['cow' => 1], ['rabbit' => 36], ['cow' => 1]],
            [['horse' => 1], ['pig' => 6], ['horse' => 1]],
            [['pig' => 1], ['rabbit' => 12], ['pig' => 1]],
        ];

        foreach ($cases as [$give, $receive, $startingHerd]) {
            [$game, $player] = $this->createGameWithHerd($startingHerd);
            $beforeState = $game->fresh()->state;

            try {
                $this->service->trade($game, $player, $give, $receive);
                $this->fail('Expected InvalidTradeException for skipped-level downgrade.');
            } catch (InvalidTradeException $exception) {
                $this->assertStringContainsString('Rozmienienie w dół', $exception->getMessage());
                $game->refresh();
                $this->assertSame(TurnPhase::Trade, $game->phase);
                $this->assertSame($beforeState, $game->state);
            }
        }
    }

    public function test_downgrade_trade_rejects_mixed_lower_species(): void
    {
        $cases = [
            [['cow' => 1], ['pig' => 2, 'sheep' => 1, 'rabbit' => 6], ['cow' => 1]],
            [['horse' => 1], ['cow' => 1, 'pig' => 3], ['horse' => 1]],
        ];

        foreach ($cases as [$give, $receive, $startingHerd]) {
            [$game, $player] = $this->createGameWithHerd($startingHerd);
            $beforeState = $game->fresh()->state;

            try {
                $this->service->trade($game, $player, $give, $receive);
                $this->fail('Expected InvalidTradeException for mixed-species downgrade.');
            } catch (InvalidTradeException $exception) {
                $this->assertStringContainsString('Rozmienienie w dół', $exception->getMessage());
                $game->refresh();
                $this->assertSame(TurnPhase::Trade, $game->phase);
                $this->assertSame($beforeState, $game->state);
            }
        }
    }

    public function test_downgrade_trade_rejects_multiple_units(): void
    {
        $cases = [
            [['cow' => 2], ['pig' => 6], ['cow' => 2]],
            [['sheep' => 2], ['rabbit' => 12], ['sheep' => 2]],
            [['cow' => 1, 'rabbit' => 6], ['pig' => 3, 'sheep' => 1], ['cow' => 1, 'rabbit' => 6]],
        ];

        foreach ($cases as [$give, $receive, $startingHerd]) {
            [$game, $player] = $this->createGameWithHerd($startingHerd);
            $beforeState = $game->fresh()->state;

            try {
                $this->service->trade($game, $player, $give, $receive);
                $this->fail('Expected InvalidTradeException for multi-unit downgrade.');
            } catch (InvalidTradeException $exception) {
                $this->assertStringContainsString('Rozmienienie w dół', $exception->getMessage());
                $game->refresh();
                $this->assertSame(TurnPhase::Trade, $game->phase);
                $this->assertSame($beforeState, $game->state);
            }
        }
    }

    public function test_multi_unit_and_mixed_upgrade_trades_remain_allowed(): void
    {
        $cases = [
            [['pig' => 2, 'sheep' => 1, 'rabbit' => 6], ['cow' => 1], ['pig' => 2, 'sheep' => 1, 'rabbit' => 6]],
            [['rabbit' => 12], ['sheep' => 2], ['rabbit' => 12]],
        ];

        foreach ($cases as [$give, $receive, $startingHerd]) {
            [$game, $player] = $this->createGameWithHerd($startingHerd);

            $result = $this->service->trade($game, $player, $give, $receive);

            $game->refresh();
            $state = GameState::fromArray($game->state ?? []);

            $this->assertFalse($result['skipped']);
            $this->assertSame(TurnPhase::Roll, $game->phase);
            $this->assertPoolInvariants($state);
        }
    }

    public function test_guard_dog_downgrade_remains_unchanged(): void
    {
        $cases = [
            [['big_dog' => 1], ['pig' => 3], ['big_dog' => 1]],
            [['horse' => 1], ['big_dog' => 2], ['horse' => 1]],
        ];

        foreach ($cases as [$give, $receive, $startingHerd]) {
            [$game, $player] = $this->createGameWithHerd($startingHerd);

            $result = $this->service->trade($game, $player, $give, $receive);

            $game->refresh();
            $state = GameState::fromArray($game->state ?? []);

            $this->assertFalse($result['skipped']);
            $this->assertSame(TurnPhase::Roll, $game->phase);
            $this->assertPoolInvariants($state);
        }
    }

    public function test_quick_trades_do_not_contain_downgrade_offers(): void
    {
        foreach (TradeService::QUICK_TRADES as $offer) {
            $this->assertLessThanOrEqual(
                $offer['receive']->rabbitValue(),
                $offer['give']->rabbitValue(),
                "Quick trade {$offer['id']} must not be a downgrade offer.",
            );
        }
    }

    public function test_skip_trade_leaves_herd_and_bank_unchanged_logs_event_and_advances_phase(): void
    {
        [$game, $player] = $this->createGameWithHerd(['rabbit' => 3, 'sheep' => 1]);
        $beforeState = $game->state;

        $result = $this->service->skip($game, $player);

        $game->refresh();
        $state = GameState::fromArray($game->state ?? []);

        $this->assertTrue($result['skipped']);
        $this->assertSame([], $result['give']);
        $this->assertSame([], $result['receive']);
        $this->assertSame(TurnPhase::Roll, $game->phase);
        $this->assertSame($beforeState['bank'], $state->bank());
        $this->assertSame($beforeState['seats']['1'], $state->herd(1));
        $this->assertCount(1, $state->log());
        $this->assertSame('trade_skip', $state->log()[0]['type']);
        $this->assertSame(1, $state->log()[0]['turn']);
        $this->assertSame(1, $state->log()[0]['seat']);
        $this->assertStringContainsString('Pominięto fazę handlu', $state->log()[0]['summary']);
        $this->assertPoolInvariants($state);
    }

    public function test_unbalanced_trade_is_rejected_without_mutating_state(): void
    {
        $unbalancedCases = [
            [['rabbit' => 5], ['sheep' => 1]],
            [['rabbit' => 7], ['sheep' => 1]],
        ];

        foreach ($unbalancedCases as [$give, $receive]) {
            [$game, $player] = $this->createGameWithHerd(['rabbit' => 10]);
            $beforeState = $game->fresh()->state;

            try {
                $this->service->trade($game, $player, $give, $receive);
                $this->fail('Expected InvalidTradeException for unbalanced trade.');
            } catch (InvalidTradeException) {
                $game->refresh();
                $this->assertSame(TurnPhase::Trade, $game->phase);
                $this->assertSame($beforeState, $game->state);
            }
        }
    }

    public function test_empty_or_invalid_trade_payload_is_rejected(): void
    {
        $invalidCases = [
            [[], ['sheep' => 1]],
            [['rabbit' => 6], []],
            [['rabbit' => 0], ['sheep' => 0]],
            [['unicorn' => 1], ['sheep' => 1]],
            [['rabbit' => -6], ['sheep' => 1]],
            [['rabbit' => '6'], ['sheep' => 1]],
            [['rabbit' => 6], ['rabbit' => 6]],
            [[0 => 6], ['sheep' => 1]],
        ];

        foreach ($invalidCases as [$give, $receive]) {
            [$game, $player] = $this->createGameWithHerd(['rabbit' => 10]);
            $beforeState = $game->fresh()->state;

            try {
                $this->service->trade($game, $player, $give, $receive);
                $this->fail('Expected InvalidTradeException for invalid trade payload.');
            } catch (InvalidTradeException) {
                $game->refresh();
                $this->assertSame(TurnPhase::Trade, $game->phase);
                $this->assertSame($beforeState, $game->state);
            }
        }
    }

    public function test_trade_is_rejected_when_player_lacks_offered_animals(): void
    {
        [$game, $player] = $this->createGameWithHerd(['rabbit' => 5]);
        $beforeState = $game->fresh()->state;

        try {
            $this->service->trade($game, $player, ['rabbit' => 6], ['sheep' => 1]);
            $this->fail('Expected InsufficientAnimalsException when player lacks offered animals.');
        } catch (InsufficientAnimalsException) {
            $game->refresh();
            $this->assertSame(TurnPhase::Trade, $game->phase);
            $this->assertSame($beforeState, $game->state);
        }
    }

    public function test_trade_is_rejected_when_bank_lacks_requested_animals(): void
    {
        // Leave 0 sheep in bank by placing all 24 sheep in player's herd
        [$game, $player] = $this->createGameWithHerd(['rabbit' => 6, 'sheep' => 24]);
        $beforeState = $game->fresh()->state;

        try {
            $this->service->trade($game, $player, ['rabbit' => 6], ['sheep' => 1]);
            $this->fail('Expected InsufficientAnimalsException when bank lacks requested animals.');
        } catch (InsufficientAnimalsException) {
            $game->refresh();
            $this->assertSame(TurnPhase::Trade, $game->phase);
            $this->assertSame($beforeState, $game->state);
        }
    }

    public function test_trade_and_skip_reject_invalid_status_phase_seat_and_finished_player(): void
    {
        $invalidCases = [
            [GameStatus::Waiting, TurnPhase::Trade, 1, null],
            [GameStatus::Finished, TurnPhase::Trade, 1, null],
            [GameStatus::Abandoned, TurnPhase::Trade, 1, null],
            [GameStatus::InProgress, TurnPhase::Roll, 1, null],
            [GameStatus::InProgress, TurnPhase::Trade, 2, null],
            [GameStatus::InProgress, TurnPhase::Trade, 1, GameResult::Win],
        ];

        foreach ($invalidCases as [$status, $phase, $currentSeat, $result]) {
            [$game, $player] = $this->createGameWithHerd(
                herd: ['rabbit' => 6],
                status: $status,
                phase: $phase,
                currentSeat: $currentSeat,
                playerResult: $result,
            );
            $beforeState = $game->fresh()->state;

            try {
                $this->service->trade($game, $player, ['rabbit' => 6], ['sheep' => 1]);
                $this->fail('Expected CannotAdvancePhaseException for invalid game/player state in trade().');
            } catch (CannotAdvancePhaseException) {
                $game->refresh();
                $this->assertSame($phase, $game->phase);
                $this->assertSame($beforeState, $game->state);
            }

            try {
                $this->service->skip($game, $player);
                $this->fail('Expected CannotAdvancePhaseException for invalid game/player state in skip().');
            } catch (CannotAdvancePhaseException) {
                $game->refresh();
                $this->assertSame($phase, $game->phase);
                $this->assertSame($beforeState, $game->state);
            }
        }
    }

    public function test_only_one_trade_is_allowed_per_turn(): void
    {
        [$game, $player] = $this->createGameWithHerd(['rabbit' => 12]);

        $this->service->trade($game, $player, ['rabbit' => 6], ['sheep' => 1]);
        $this->assertSame(TurnPhase::Roll, $game->fresh()->phase);

        $this->expectException(CannotAdvancePhaseException::class);

        $this->service->trade($game, $player, ['rabbit' => 6], ['sheep' => 1]);
    }

    public function test_trade_appends_structured_polish_log_entry_preserving_existing_log(): void
    {
        [$game, $player] = $this->createGameWithHerd(['rabbit' => 6], turnCount: 3);

        $state = GameState::fromArray($game->state ?? []);
        $state->appendLog([
            'turn' => 2,
            'seat' => 1,
            'type' => 'roll',
            'summary' => 'Poprzedni wpis.',
        ]);
        $game->update(['state' => $state->toArray()]);

        $this->service->trade($game, $player, ['rabbit' => 6], ['sheep' => 1]);

        $updatedState = GameState::fromArray($game->fresh()->state ?? []);
        $log = $updatedState->log();

        $this->assertCount(2, $log);
        $this->assertSame('roll', $log[0]['type']);
        $this->assertSame(3, $log[1]['turn']);
        $this->assertSame(1, $log[1]['seat']);
        $this->assertSame('trade', $log[1]['type']);
        $this->assertSame(['rabbit' => 6], $log[1]['give']);
        $this->assertSame(['sheep' => 1], $log[1]['receive']);
        $this->assertStringContainsString('6× Królik', $log[1]['summary']);
        $this->assertStringContainsString('1× Owca', $log[1]['summary']);
    }

    public function test_available_quick_trades_returns_empty_for_initial_herd(): void
    {
        $state = GameState::initial([1]);

        $this->assertSame([], $this->service->availableQuickTrades($state, 1));
    }

    public function test_available_quick_trades_returns_only_affordable_and_in_stock_offers(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Rabbit, 5); // total: 6 rabbits
        $state->transferFromBank(1, Animal::Sheep, 2);  // total: 2 sheep

        $ids = array_column($this->service->availableQuickTrades($state, 1), 'id');
        $this->assertSame([
            '6_rabbit_to_1_sheep',
            '6_rabbit_to_1_small_dog',
            '2_sheep_to_1_pig',
        ], $ids);

        // Exhaust all small dogs in bank -> small dog offer disappears
        $state->transferFromBank(1, Animal::SmallDog, Animal::SmallDog->bankLimit());
        $idsWithoutSmallDog = array_column($this->service->availableQuickTrades($state, 1), 'id');
        $this->assertSame([
            '6_rabbit_to_1_sheep',
            '2_sheep_to_1_pig',
        ], $idsWithoutSmallDog);

        // Exhaust all remaining sheep in bank -> rabbit->sheep offer disappears
        $state->transferFromBank(1, Animal::Sheep, $state->bankCount(Animal::Sheep));
        $idsWithoutSheepInBank = array_column($this->service->availableQuickTrades($state, 1), 'id');
        $this->assertSame([
            '2_sheep_to_1_pig',
        ], $idsWithoutSheepInBank);

        // Unknown seat returns empty list
        $this->assertSame([], $this->service->availableQuickTrades($state, 99));
    }

    /**
     * Create an in-progress (or custom) game with a single player and exact herd counts.
     *
     * @param  array<string, int>  $herd
     * @return array{0: Game, 1: GamePlayer}
     */
    private function createGameWithHerd(
        array $herd,
        GameStatus $status = GameStatus::InProgress,
        TurnPhase $phase = TurnPhase::Trade,
        int $currentSeat = 1,
        ?GameResult $playerResult = null,
        int $turnCount = 1,
    ): array {
        $state = GameState::initial([1]);
        $state->transferToBank(1, Animal::Rabbit, 1);

        foreach ($herd as $animalValue => $count) {
            if ($count > 0) {
                $state->transferFromBank(1, Animal::from($animalValue), $count);
            }
        }

        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => $status,
            'phase' => $phase,
            'turn_count' => $turnCount,
            'current_seat' => $currentSeat,
            'state' => $state->toArray(),
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => $playerResult,
        ]);

        return [$game, $player];
    }

    private function assertPoolInvariants(GameState $state): void
    {
        foreach (Animal::cases() as $animal) {
            $total = $state->bankCount($animal) + $state->herdCount(1, $animal);
            $this->assertSame($animal->bankLimit(), $total, "Pool invariant broken for {$animal->value}.");
        }
    }
}

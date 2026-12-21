<?php

namespace Tests\Unit\Domain\Game;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\DieFace;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Exceptions\CannotAdvancePhaseException;
use App\Domain\Game\Services\RollService;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RollServiceTest extends TestCase
{
    use RefreshDatabase;

    private RollService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new RollService;
    }

    public function test_breeding_single_species_and_matching_pair_respects_floor_formula(): void
    {
        // 1 rabbit + 1 rolled rabbit => floor((1 + 1) / 2) = +1 (total 2)
        // 0 sheep + 1 rolled sheep => floor((0 + 1) / 2) = +0 (total 0)
        [$game, $player] = $this->createGameWithHerd([
            'rabbit' => 1,
            'sheep' => 0,
        ]);

        $result = $this->service->roll($game, $player, [
            'green' => DieFace::Rabbit,
            'red' => DieFace::Sheep,
        ]);

        $state = GameState::fromArray($game->fresh()->state ?? []);
        $this->assertSame(2, $state->herdCount(1, Animal::Rabbit));
        $this->assertSame(0, $state->herdCount(1, Animal::Sheep));
        $this->assertSame(['rabbit' => 1], $result['gains']);
        $this->assertPoolInvariants($state);

        // 1 rabbit + 2 rolled rabbits => floor((1 + 2) / 2) = +1 (total 2)
        [$game2, $player2] = $this->createGameWithHerd([
            'rabbit' => 1,
        ]);

        $result2 = $this->service->roll($game2, $player2, [
            'green' => DieFace::Rabbit,
            'red' => DieFace::Rabbit,
        ]);

        $state2 = GameState::fromArray($game2->fresh()->state ?? []);
        $this->assertSame(2, $state2->herdCount(1, Animal::Rabbit));
        $this->assertSame(['rabbit' => 1], $result2['gains']);
        $this->assertPoolInvariants($state2);

        // 3 pigs + 1 rolled pig => floor((3 + 1) / 2) = +2 (total 5)
        [$game3, $player3] = $this->createGameWithHerd([
            'pig' => 3,
        ]);

        $result3 = $this->service->roll($game3, $player3, [
            'green' => DieFace::Pig,
            'red' => DieFace::Horse,
        ]);

        $state3 = GameState::fromArray($game3->fresh()->state ?? []);
        $this->assertSame(5, $state3->herdCount(1, Animal::Pig));
        $this->assertSame(0, $state3->herdCount(1, Animal::Horse));
        $this->assertSame(['pig' => 2], $result3['gains']);
        $this->assertPoolInvariants($state3);

        // 0 rabbits + 2 rolled rabbits => floor((0 + 2) / 2) = +1 (total 1)
        [$game4, $player4] = $this->createGameWithHerd([
            'rabbit' => 0,
        ]);

        $result4 = $this->service->roll($game4, $player4, [
            'green' => DieFace::Rabbit,
            'red' => DieFace::Rabbit,
        ]);

        $state4 = GameState::fromArray($game4->fresh()->state ?? []);
        $this->assertSame(1, $state4->herdCount(1, Animal::Rabbit));
        $this->assertSame(['rabbit' => 1], $result4['gains']);
        $this->assertPoolInvariants($state4);
    }

    public function test_breeding_caps_gain_at_remaining_bank_pool(): void
    {
        // Only 2 rabbits left in bank (58 owned by seat 1). Pair roll yields floor((58 + 2) / 2) = 30, capped to 2.
        [$game, $player] = $this->createGameWithHerd([
            'rabbit' => 58,
        ]);

        $result = $this->service->roll($game, $player, [
            'green' => DieFace::Rabbit,
            'red' => DieFace::Rabbit,
        ]);

        $state = GameState::fromArray($game->fresh()->state ?? []);
        $this->assertSame(60, $state->herdCount(1, Animal::Rabbit));
        $this->assertSame(0, $state->bankCount(Animal::Rabbit));
        $this->assertSame(['rabbit' => 2], $result['gains']);
        $this->assertPoolInvariants($state);

        // Second roll with empty bank yields 0 gain.
        $result2 = $this->service->roll($game->fresh(), $player, [
            'green' => DieFace::Rabbit,
            'red' => DieFace::Rabbit,
        ]);

        $state2 = GameState::fromArray($game->fresh()->state ?? []);
        $this->assertSame(60, $state2->herdCount(1, Animal::Rabbit));
        $this->assertSame(0, $state2->bankCount(Animal::Rabbit));
        $this->assertSame([], $result2['gains']);
        $this->assertPoolInvariants($state2);
    }

    public function test_fox_attack_consumes_small_dog_and_protects_rabbits(): void
    {
        [$game, $player] = $this->createGameWithHerd([
            'rabbit' => 5,
            'small_dog' => 1,
        ]);

        $result = $this->service->roll($game, $player, [
            'green' => DieFace::Sheep,
            'red' => DieFace::Fox,
        ]);

        $state = GameState::fromArray($game->fresh()->state ?? []);
        $this->assertSame(5, $state->herdCount(1, Animal::Rabbit));
        $this->assertSame(0, $state->herdCount(1, Animal::SmallDog));
        $this->assertSame(4, $state->bankCount(Animal::SmallDog));
        $this->assertSame(['small_dog' => 1], $result['dogs_used']);
        $this->assertSame([], $result['losses']);
        $this->assertPoolInvariants($state);
    }

    public function test_fox_attack_without_small_dog_reduces_rabbits_to_one_and_keeps_zero_at_zero(): void
    {
        [$game, $player] = $this->createGameWithHerd([
            'rabbit' => 5,
        ]);

        $result = $this->service->roll($game, $player, [
            'green' => DieFace::Cow,
            'red' => DieFace::Fox,
        ]);

        $state = GameState::fromArray($game->fresh()->state ?? []);
        $this->assertSame(1, $state->herdCount(1, Animal::Rabbit));
        $this->assertSame(59, $state->bankCount(Animal::Rabbit));
        $this->assertSame(['rabbit' => 4], $result['losses']);
        $this->assertPoolInvariants($state);

        // 1 rabbit stays 1
        [$gameOne, $playerOne] = $this->createGameWithHerd([
            'rabbit' => 1,
        ]);

        $resultOne = $this->service->roll($gameOne, $playerOne, [
            'green' => DieFace::Cow,
            'red' => DieFace::Fox,
        ]);

        $stateOne = GameState::fromArray($gameOne->fresh()->state ?? []);
        $this->assertSame(1, $stateOne->herdCount(1, Animal::Rabbit));
        $this->assertSame([], $resultOne['losses']);
        $this->assertPoolInvariants($stateOne);

        // 0 rabbits stays 0
        [$gameZero, $playerZero] = $this->createGameWithHerd([
            'rabbit' => 0,
        ]);

        $resultZero = $this->service->roll($gameZero, $playerZero, [
            'green' => DieFace::Cow,
            'red' => DieFace::Fox,
        ]);

        $stateZero = GameState::fromArray($gameZero->fresh()->state ?? []);
        $this->assertSame(0, $stateZero->herdCount(1, Animal::Rabbit));
        $this->assertSame([], $resultZero['losses']);
        $this->assertPoolInvariants($stateZero);
    }

    public function test_wolf_attack_consumes_big_dog_and_protects_entire_herd(): void
    {
        [$game, $player] = $this->createGameWithHerd([
            'rabbit' => 4,
            'sheep' => 3,
            'pig' => 2,
            'cow' => 1,
            'horse' => 1,
            'small_dog' => 1,
            'big_dog' => 1,
        ]);

        $result = $this->service->roll($game, $player, [
            'green' => DieFace::Wolf,
            'red' => DieFace::Horse,
        ]);

        $state = GameState::fromArray($game->fresh()->state ?? []);
        // Breeding runs before wolf attack: 1 horse + 1 rolled horse => +1 => 2 horses.
        $this->assertSame(4, $state->herdCount(1, Animal::Rabbit));
        $this->assertSame(3, $state->herdCount(1, Animal::Sheep));
        $this->assertSame(2, $state->herdCount(1, Animal::Pig));
        $this->assertSame(1, $state->herdCount(1, Animal::Cow));
        $this->assertSame(2, $state->herdCount(1, Animal::Horse));
        $this->assertSame(1, $state->herdCount(1, Animal::SmallDog));
        $this->assertSame(0, $state->herdCount(1, Animal::BigDog));
        $this->assertSame(2, $state->bankCount(Animal::BigDog));
        $this->assertSame(['big_dog' => 1], $result['dogs_used']);
        $this->assertSame([], $result['losses']);
        $this->assertPoolInvariants($state);
    }

    public function test_wolf_attack_without_big_dog_resets_sheep_pig_cow_and_protects_rabbit_horse_small_dog(): void
    {
        [$game, $player] = $this->createGameWithHerd([
            'rabbit' => 4,
            'sheep' => 3,
            'pig' => 2,
            'cow' => 1,
            'horse' => 1,
            'small_dog' => 1,
        ]);

        $result = $this->service->roll($game, $player, [
            'green' => DieFace::Wolf,
            'red' => DieFace::Sheep,
        ]);

        $state = GameState::fromArray($game->fresh()->state ?? []);
        // Breeding runs before wolf attack: 3 sheep + 1 rolled sheep => +2 => 5 sheep, then wolf clears all 5.
        $this->assertSame(4, $state->herdCount(1, Animal::Rabbit));
        $this->assertSame(0, $state->herdCount(1, Animal::Sheep));
        $this->assertSame(0, $state->herdCount(1, Animal::Pig));
        $this->assertSame(0, $state->herdCount(1, Animal::Cow));
        $this->assertSame(1, $state->herdCount(1, Animal::Horse));
        $this->assertSame(1, $state->herdCount(1, Animal::SmallDog));
        $this->assertSame([
            'sheep' => 5,
            'pig' => 2,
            'cow' => 1,
        ], $result['losses']);
        $this->assertPoolInvariants($state);
    }

    public function test_simultaneous_wolf_and_fox_resolve_independently_with_and_without_dogs(): void
    {
        // Both dogs present
        [$gameBoth, $playerBoth] = $this->createGameWithHerd([
            'rabbit' => 5,
            'sheep' => 3,
            'small_dog' => 1,
            'big_dog' => 1,
        ]);

        $resultBoth = $this->service->roll($gameBoth, $playerBoth, [
            'green' => DieFace::Wolf,
            'red' => DieFace::Fox,
        ]);

        $stateBoth = GameState::fromArray($gameBoth->fresh()->state ?? []);
        $this->assertSame(5, $stateBoth->herdCount(1, Animal::Rabbit));
        $this->assertSame(3, $stateBoth->herdCount(1, Animal::Sheep));
        $this->assertSame(0, $stateBoth->herdCount(1, Animal::SmallDog));
        $this->assertSame(0, $stateBoth->herdCount(1, Animal::BigDog));
        $this->assertSame(['small_dog' => 1, 'big_dog' => 1], $resultBoth['dogs_used']);
        $this->assertSame([], $resultBoth['losses']);
        $this->assertPoolInvariants($stateBoth);

        // Only small dog: rabbits protected, sheep/pig/cow lost
        [$gameSmall, $playerSmall] = $this->createGameWithHerd([
            'rabbit' => 5,
            'sheep' => 2,
            'pig' => 1,
            'cow' => 1,
            'horse' => 1,
            'small_dog' => 1,
        ]);

        $resultSmall = $this->service->roll($gameSmall, $playerSmall, [
            'green' => DieFace::Wolf,
            'red' => DieFace::Fox,
        ]);

        $stateSmall = GameState::fromArray($gameSmall->fresh()->state ?? []);
        $this->assertSame(5, $stateSmall->herdCount(1, Animal::Rabbit));
        $this->assertSame(0, $stateSmall->herdCount(1, Animal::Sheep));
        $this->assertSame(0, $stateSmall->herdCount(1, Animal::Pig));
        $this->assertSame(0, $stateSmall->herdCount(1, Animal::Cow));
        $this->assertSame(1, $stateSmall->herdCount(1, Animal::Horse));
        $this->assertSame(0, $stateSmall->herdCount(1, Animal::SmallDog));
        $this->assertSame(['small_dog' => 1], $resultSmall['dogs_used']);
        $this->assertSame(['sheep' => 2, 'pig' => 1, 'cow' => 1], $resultSmall['losses']);
        $this->assertPoolInvariants($stateSmall);

        // Only big dog: sheep/pig/cow protected, rabbits reduced to 1
        [$gameBig, $playerBig] = $this->createGameWithHerd([
            'rabbit' => 5,
            'sheep' => 2,
            'big_dog' => 1,
        ]);

        $resultBig = $this->service->roll($gameBig, $playerBig, [
            'green' => DieFace::Wolf,
            'red' => DieFace::Fox,
        ]);

        $stateBig = GameState::fromArray($gameBig->fresh()->state ?? []);
        $this->assertSame(1, $stateBig->herdCount(1, Animal::Rabbit));
        $this->assertSame(2, $stateBig->herdCount(1, Animal::Sheep));
        $this->assertSame(0, $stateBig->herdCount(1, Animal::BigDog));
        $this->assertSame(['big_dog' => 1], $resultBig['dogs_used']);
        $this->assertSame(['rabbit' => 4], $resultBig['losses']);
        $this->assertPoolInvariants($stateBig);

        // No dogs: both attacks apply independently
        [$gameNone, $playerNone] = $this->createGameWithHerd([
            'rabbit' => 5,
            'sheep' => 2,
            'pig' => 1,
            'cow' => 1,
            'horse' => 1,
        ]);

        $resultNone = $this->service->roll($gameNone, $playerNone, [
            'green' => DieFace::Wolf,
            'red' => DieFace::Fox,
        ]);

        $stateNone = GameState::fromArray($gameNone->fresh()->state ?? []);
        $this->assertSame(1, $stateNone->herdCount(1, Animal::Rabbit));
        $this->assertSame(0, $stateNone->herdCount(1, Animal::Sheep));
        $this->assertSame(0, $stateNone->herdCount(1, Animal::Pig));
        $this->assertSame(0, $stateNone->herdCount(1, Animal::Cow));
        $this->assertSame(1, $stateNone->herdCount(1, Animal::Horse));
        $this->assertSame([], $resultNone['dogs_used']);
        $this->assertSame(['rabbit' => 4, 'sheep' => 2, 'pig' => 1, 'cow' => 1], $resultNone['losses']);
        $this->assertPoolInvariants($stateNone);
    }

    public function test_breeding_runs_before_fox_attack(): void
    {
        // Per SUP-22: 4 rabbits + green rabbit + red fox (no small dog):
        // 1) Breeding: floor((4 + 1) / 2) = +2 => 6 rabbits
        // 2) Fox attack: reduces 6 rabbits to 1 (5 returned to bank)
        [$game, $player] = $this->createGameWithHerd([
            'rabbit' => 4,
        ]);

        $result = $this->service->roll($game, $player, [
            'green' => DieFace::Rabbit,
            'red' => DieFace::Fox,
        ]);

        $state = GameState::fromArray($game->fresh()->state ?? []);
        $this->assertSame(1, $state->herdCount(1, Animal::Rabbit));
        $this->assertSame(['rabbit' => 2], $result['gains']);
        $this->assertSame(['rabbit' => 5], $result['losses']);
        $this->assertPoolInvariants($state);
    }

    public function test_roll_rejects_invalid_status_phase_seat_and_finished_player(): void
    {
        $invalidCases = [
            ['status' => GameStatus::Waiting, 'phase' => TurnPhase::Roll, 'current_seat' => 1, 'result' => null],
            ['status' => GameStatus::Finished, 'phase' => TurnPhase::Roll, 'current_seat' => 1, 'result' => null],
            ['status' => GameStatus::Abandoned, 'phase' => TurnPhase::Roll, 'current_seat' => 1, 'result' => null],
            ['status' => GameStatus::InProgress, 'phase' => TurnPhase::Trade, 'current_seat' => 1, 'result' => null],
            ['status' => GameStatus::InProgress, 'phase' => TurnPhase::Roll, 'current_seat' => 2, 'result' => null],
            ['status' => GameStatus::InProgress, 'phase' => TurnPhase::Roll, 'current_seat' => 1, 'result' => GameResult::Loss],
        ];

        foreach ($invalidCases as $case) {
            [$game, $player] = $this->createGameWithHerd(
                herd: ['rabbit' => 1],
                status: $case['status'],
                phase: $case['phase'],
                currentSeat: $case['current_seat'],
                result: $case['result'],
            );

            try {
                $this->service->roll($game, $player, [
                    'green' => DieFace::Rabbit,
                    'red' => DieFace::Rabbit,
                ]);
                $this->fail('Expected CannotAdvancePhaseException to be thrown.');
            } catch (CannotAdvancePhaseException) {
                $state = GameState::fromArray($game->fresh()->state ?? []);
                $this->assertNull($state->lastRoll());
                $this->assertSame([], $state->log());
            }
        }
    }

    public function test_roll_records_last_roll_and_appends_log_entry_preserving_total_animal_pool(): void
    {
        [$game, $player] = $this->createGameWithHerd([
            'rabbit' => 3,
        ]);

        $this->service->roll($game, $player, [
            'green' => DieFace::Rabbit,
            'red' => DieFace::Fox,
        ]);

        $state = GameState::fromArray($game->fresh()->state ?? []);
        $this->assertEquals([
            'green' => 'rabbit',
            'red' => 'fox',
            'seat' => 1,
            'turn' => 1,
        ], $state->lastRoll());

        $log = $state->log();
        $this->assertCount(1, $log);
        $this->assertSame(1, $log[0]['turn']);
        $this->assertSame(1, $log[0]['seat']);
        $this->assertSame('roll', $log[0]['type']);
        $this->assertSame('rabbit', $log[0]['green']);
        $this->assertSame('fox', $log[0]['red']);
        $this->assertSame(['rabbit' => 2], $log[0]['gains']);
        $this->assertSame(['rabbit' => 4], $log[0]['losses']);
        $this->assertSame([], $log[0]['dogs_used']);
        $this->assertIsString($log[0]['summary']);
        $this->assertStringContainsString('Królik', $log[0]['summary']);
        $this->assertStringContainsString('Lis', $log[0]['summary']);
        $this->assertPoolInvariants($state);
    }

    /**
     * @param  array<string, int>  $herd
     * @return array{0: Game, 1: GamePlayer}
     */
    private function createGameWithHerd(
        array $herd,
        GameStatus $status = GameStatus::InProgress,
        TurnPhase $phase = TurnPhase::Roll,
        int $currentSeat = 1,
        ?GameResult $result = null,
    ): array {
        $state = GameState::initial([1]);

        // Reset starting rabbit before applying custom test herd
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
            'turn_count' => 1,
            'current_seat' => $currentSeat,
            'state' => $state->toArray(),
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => $result,
        ]);

        return [$game, $player];
    }

    private function assertPoolInvariants(GameState $state): void
    {
        foreach (Animal::cases() as $animal) {
            $this->assertSame(
                $animal->bankLimit(),
                $state->bankCount($animal) + $state->herdCount(1, $animal),
                "Pool invariant violated for {$animal->value}.",
            );
        }
    }
}

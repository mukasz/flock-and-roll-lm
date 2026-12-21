<?php

namespace Tests\Unit\Domain\Game;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Exceptions\InsufficientAnimalsException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class GameStateTest extends TestCase
{
    public function test_initial_state_gives_one_rabbit_to_each_player_and_preserves_total_pool(): void
    {
        $single = GameState::initial([1]);

        $this->assertSame(59, $single->bankCount(Animal::Rabbit));
        $this->assertSame(1, $single->herdCount(1, Animal::Rabbit));
        $this->assertTotalPoolMatchesLimits($single, [1]);

        $multi = GameState::initial([1, 2]);

        $this->assertSame(58, $multi->bankCount(Animal::Rabbit));
        $this->assertSame(1, $multi->herdCount(1, Animal::Rabbit));
        $this->assertSame(1, $multi->herdCount(2, Animal::Rabbit));
        $this->assertTotalPoolMatchesLimits($multi, [1, 2]);
    }

    public function test_initial_rejects_empty_seats(): void
    {
        $this->expectException(InvalidArgumentException::class);

        GameState::initial([]);
    }

    public function test_initial_rejects_duplicate_seats(): void
    {
        $this->expectException(InvalidArgumentException::class);

        GameState::initial([1, 1]);
    }

    public function test_initial_rejects_non_positive_seat(): void
    {
        $this->expectException(InvalidArgumentException::class);

        GameState::initial([0]);
    }

    public function test_from_array_and_to_array_round_trip_preserves_state_and_extra_keys(): void
    {
        $raw = [
            'last_roll' => [
                'green' => 'sheep',
                'red' => 'pig',
                'seat' => 1,
                'turn' => 2,
            ],
            'bank' => [
                'rabbit' => 59,
                'sheep' => 23,
                'pig' => 20,
                'cow' => 12,
                'horse' => 6,
                'small_dog' => 4,
                'big_dog' => 2,
            ],
            'seats' => [
                '1' => [
                    'rabbit' => 1,
                    'sheep' => 1,
                    'pig' => 0,
                    'cow' => 0,
                    'horse' => 0,
                    'small_dog' => 0,
                    'big_dog' => 0,
                ],
            ],
            'log' => [
                ['type' => 'roll', 'turn' => 2],
            ],
        ];

        $state = GameState::fromArray($raw);

        $this->assertSame($raw, $state->toArray());
        $this->assertTrue($state->hasSeat(1));
        $this->assertFalse($state->hasSeat(2));
        $this->assertSame(1, $state->herdCount(1, Animal::Sheep));
        $this->assertSame(23, $state->bankCount(Animal::Sheep));
    }

    public function test_from_array_fills_missing_animals_with_zero(): void
    {
        $state = GameState::fromArray([
            'bank' => ['rabbit' => 50],
            'seats' => ['1' => ['rabbit' => 2]],
        ]);

        $this->assertSame(50, $state->bankCount(Animal::Rabbit));
        $this->assertSame(0, $state->bankCount(Animal::Sheep));
        $this->assertSame(2, $state->herdCount(1, Animal::Rabbit));
        $this->assertSame(0, $state->herdCount(1, Animal::Horse));
    }

    public function test_transfer_from_bank_moves_full_amount_and_preserves_total_pool(): void
    {
        $state = GameState::initial([1]);

        $moved = $state->transferFromBank(1, Animal::Sheep, 3);

        $this->assertSame(3, $moved);
        $this->assertSame(21, $state->bankCount(Animal::Sheep));
        $this->assertSame(3, $state->herdCount(1, Animal::Sheep));
        $this->assertTotalPoolMatchesLimits($state, [1]);
    }

    public function test_transfer_from_bank_allows_partial_transfer_when_breeding(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Horse, 5);

        $moved = $state->transferFromBank(1, Animal::Horse, 3, allowPartial: true);

        $this->assertSame(1, $moved);
        $this->assertSame(0, $state->bankCount(Animal::Horse));
        $this->assertSame(6, $state->herdCount(1, Animal::Horse));

        $movedFromEmpty = $state->transferFromBank(1, Animal::Horse, 2, allowPartial: true);

        $this->assertSame(0, $movedFromEmpty);
        $this->assertSame(0, $state->bankCount(Animal::Horse));
        $this->assertSame(6, $state->herdCount(1, Animal::Horse));
        $this->assertTotalPoolMatchesLimits($state, [1]);
    }

    public function test_transfer_from_bank_throws_and_leaves_state_unchanged_when_insufficient_in_strict_mode(): void
    {
        $state = GameState::initial([1]);

        try {
            $state->transferFromBank(1, Animal::BigDog, 3);
            $this->fail('Expected InsufficientAnimalsException to be thrown.');
        } catch (InsufficientAnimalsException) {
            $this->assertSame(2, $state->bankCount(Animal::BigDog));
            $this->assertSame(0, $state->herdCount(1, Animal::BigDog));
        }
    }

    public function test_transfer_to_bank_returns_animals_to_bank_and_preserves_total_pool(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Pig, 4);

        $moved = $state->transferToBank(1, Animal::Pig, 2);

        $this->assertSame(2, $moved);
        $this->assertSame(18, $state->bankCount(Animal::Pig));
        $this->assertSame(2, $state->herdCount(1, Animal::Pig));
        $this->assertTotalPoolMatchesLimits($state, [1]);
    }

    public function test_transfer_to_bank_throws_and_leaves_state_unchanged_when_player_lacks_animals(): void
    {
        $state = GameState::initial([1]);

        try {
            $state->transferToBank(1, Animal::Rabbit, 2);
            $this->fail('Expected InsufficientAnimalsException to be thrown.');
        } catch (InsufficientAnimalsException) {
            $this->assertSame(59, $state->bankCount(Animal::Rabbit));
            $this->assertSame(1, $state->herdCount(1, Animal::Rabbit));
        }
    }

    public function test_transfer_from_bank_rejects_negative_amount(): void
    {
        $state = GameState::initial([1]);

        $this->expectException(InvalidArgumentException::class);
        $state->transferFromBank(1, Animal::Rabbit, -1);
    }

    public function test_transfer_to_bank_rejects_unknown_seat(): void
    {
        $state = GameState::initial([1]);

        $this->expectException(InvalidArgumentException::class);
        $state->transferToBank(99, Animal::Rabbit, 1);
    }

    public function test_transfers_with_zero_amount_return_zero_and_leave_state_unchanged(): void
    {
        $state = GameState::initial([1]);
        $before = $state->toArray();

        $this->assertSame(0, $state->transferFromBank(1, Animal::Rabbit, 0));
        $this->assertSame(0, $state->transferFromBank(1, Animal::BigDog, 0, allowPartial: true));
        $this->assertSame(0, $state->transferToBank(1, Animal::Sheep, 0));
        $this->assertSame($before, $state->toArray());
    }

    public function test_farm_species_count_counts_distinct_victory_animals_ignoring_guard_dogs_and_duplicates(): void
    {
        $state = GameState::initial([1]);
        $this->assertSame(1, $state->farmSpeciesCount(1));

        $state->transferFromBank(1, Animal::Rabbit, 4);
        $state->transferFromBank(1, Animal::SmallDog, 1);
        $state->transferFromBank(1, Animal::BigDog, 1);
        $this->assertSame(1, $state->farmSpeciesCount(1));

        $state->transferFromBank(1, Animal::Sheep, 2);
        $state->transferFromBank(1, Animal::Pig, 1);
        $this->assertSame(3, $state->farmSpeciesCount(1));

        $state->transferFromBank(1, Animal::Cow, 1);
        $state->transferFromBank(1, Animal::Horse, 1);
        $this->assertSame(5, $state->farmSpeciesCount(1));
    }

    public function test_farm_species_count_throws_for_unknown_seat(): void
    {
        $state = GameState::initial([1]);

        $this->expectException(InvalidArgumentException::class);
        $state->farmSpeciesCount(99);
    }

    public function test_has_winning_herd_returns_true_with_all_five_farm_animals_without_dogs(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Sheep, 1);
        $state->transferFromBank(1, Animal::Pig, 1);
        $state->transferFromBank(1, Animal::Cow, 1);
        $state->transferFromBank(1, Animal::Horse, 1);

        $this->assertSame(0, $state->herdCount(1, Animal::SmallDog));
        $this->assertSame(0, $state->herdCount(1, Animal::BigDog));
        $this->assertTrue($state->hasWinningHerd(1));
    }

    public function test_has_winning_herd_returns_false_when_any_required_species_is_missing(): void
    {
        foreach (GameState::VICTORY_ANIMALS as $missingAnimal) {
            $state = GameState::initial([1]);
            $state->transferFromBank(1, Animal::Sheep, 1);
            $state->transferFromBank(1, Animal::Pig, 1);
            $state->transferFromBank(1, Animal::Cow, 1);
            $state->transferFromBank(1, Animal::Horse, 1);
            $state->transferFromBank(1, Animal::SmallDog, 1);
            $state->transferFromBank(1, Animal::BigDog, 1);
            $state->transferToBank(1, $missingAnimal, 1);

            $this->assertFalse(
                $state->hasWinningHerd(1),
                "Expected hasWinningHerd to return false when missing {$missingAnimal->value}."
            );
        }
    }

    public function test_has_winning_herd_rejects_unknown_seat(): void
    {
        $state = GameState::initial([1]);

        $this->expectException(InvalidArgumentException::class);
        $state->hasWinningHerd(99);
    }

    public function test_add_seat_initializes_herd_and_transfers_starting_rabbit_from_bank(): void
    {
        $state = GameState::initial([1]);

        $state->addSeat(2);

        $this->assertTrue($state->hasSeat(2));
        $this->assertSame(58, $state->bankCount(Animal::Rabbit));
        $this->assertSame(1, $state->herdCount(2, Animal::Rabbit));
        $this->assertSame(0, $state->herdCount(2, Animal::Sheep));
        $this->assertTotalPoolMatchesLimits($state, [1, 2]);
    }

    public function test_add_seat_throws_for_non_positive_seat(): void
    {
        $state = GameState::initial([1]);

        $this->expectException(InvalidArgumentException::class);
        $state->addSeat(0);
    }

    public function test_add_seat_throws_for_duplicate_seat(): void
    {
        $state = GameState::initial([1]);

        $this->expectException(InvalidArgumentException::class);
        $state->addSeat(1);
    }

    public function test_remove_seat_returns_all_animals_to_bank_and_deletes_seat(): void
    {
        $state = GameState::initial([1, 2]);
        $state->transferFromBank(2, Animal::Sheep, 2);

        $state->removeSeat(2);

        $this->assertFalse($state->hasSeat(2));
        $this->assertSame(59, $state->bankCount(Animal::Rabbit));
        $this->assertSame(24, $state->bankCount(Animal::Sheep));
        $this->assertTotalPoolMatchesLimits($state, [1]);
    }

    public function test_remove_seat_throws_for_unknown_seat(): void
    {
        $state = GameState::initial([1]);

        $this->expectException(InvalidArgumentException::class);
        $state->removeSeat(99);
    }

    /**
     * @param  list<int>  $seats
     */
    private function assertTotalPoolMatchesLimits(GameState $state, array $seats): void
    {
        foreach (Animal::cases() as $animal) {
            $total = $state->bankCount($animal);

            foreach ($seats as $seat) {
                $total += $state->herdCount($seat, $animal);
            }

            $this->assertSame($animal->bankLimit(), $total, "Pool mismatch for {$animal->value}");
        }
    }
}

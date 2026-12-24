<?php

namespace Tests\Unit\Domain\Game;

use App\Domain\Game\Enums\Animal;
use PHPUnit\Framework\TestCase;

class AnimalTest extends TestCase
{
    public function test_all_seven_animals_have_expected_bank_limits(): void
    {
        $this->assertCount(7, Animal::cases());

        $this->assertSame(60, Animal::Rabbit->bankLimit());
        $this->assertSame(24, Animal::Sheep->bankLimit());
        $this->assertSame(20, Animal::Pig->bankLimit());
        $this->assertSame(12, Animal::Cow->bankLimit());
        $this->assertSame(6, Animal::Horse->bankLimit());
        $this->assertSame(4, Animal::SmallDog->bankLimit());
        $this->assertSame(2, Animal::BigDog->bankLimit());
    }

    public function test_all_seven_animals_have_expected_rabbit_values(): void
    {
        $this->assertSame(1, Animal::Rabbit->rabbitValue());
        $this->assertSame(6, Animal::Sheep->rabbitValue());
        $this->assertSame(12, Animal::Pig->rabbitValue());
        $this->assertSame(36, Animal::Cow->rabbitValue());
        $this->assertSame(72, Animal::Horse->rabbitValue());
        $this->assertSame(6, Animal::SmallDog->rabbitValue());
        $this->assertSame(36, Animal::BigDog->rabbitValue());
    }

    public function test_all_seven_animals_have_polish_labels(): void
    {
        $this->assertSame('Królik', Animal::Rabbit->label());
        $this->assertSame('Owca', Animal::Sheep->label());
        $this->assertSame('Świnia', Animal::Pig->label());
        $this->assertSame('Krowa', Animal::Cow->label());
        $this->assertSame('Koń', Animal::Horse->label());
        $this->assertSame('Mały pies', Animal::SmallDog->label());
        $this->assertSame('Duży pies', Animal::BigDog->label());
    }

    public function test_farm_animals_and_guard_dogs_partition_all_species(): void
    {
        $farmAnimals = Animal::farmAnimals();
        $guardDogs = Animal::guardDogs();

        $this->assertSame([
            Animal::Rabbit,
            Animal::Sheep,
            Animal::Pig,
            Animal::Cow,
            Animal::Horse,
        ], $farmAnimals);

        $this->assertSame([
            Animal::SmallDog,
            Animal::BigDog,
        ], $guardDogs);

        $all = array_merge($farmAnimals, $guardDogs);
        $this->assertCount(count(Animal::cases()), $all);

        foreach ($farmAnimals as $animal) {
            $this->assertFalse($animal->isGuardDog());
        }

        foreach ($guardDogs as $dog) {
            $this->assertTrue($dog->isGuardDog());
        }
    }

    public function test_downgrade_target_returns_single_step_farm_animal_rules(): void
    {
        $this->assertSame(['animal' => Animal::Cow, 'count' => 2], Animal::Horse->downgradeTarget());
        $this->assertSame(['animal' => Animal::Pig, 'count' => 3], Animal::Cow->downgradeTarget());
        $this->assertSame(['animal' => Animal::Sheep, 'count' => 2], Animal::Pig->downgradeTarget());
        $this->assertSame(['animal' => Animal::Rabbit, 'count' => 6], Animal::Sheep->downgradeTarget());

        $this->assertNull(Animal::Rabbit->downgradeTarget());
        $this->assertNull(Animal::SmallDog->downgradeTarget());
        $this->assertNull(Animal::BigDog->downgradeTarget());
    }
}

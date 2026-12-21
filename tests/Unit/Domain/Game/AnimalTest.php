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
}

<?php

namespace App\Domain\Game\Enums;

enum Animal: string
{
    case Rabbit = 'rabbit';
    case Sheep = 'sheep';
    case Pig = 'pig';
    case Cow = 'cow';
    case Horse = 'horse';
    case SmallDog = 'small_dog';
    case BigDog = 'big_dog';

    /**
     * Get the five farm animal species required to win the game.
     *
     * @return list<self>
     */
    public static function farmAnimals(): array
    {
        return [
            self::Rabbit,
            self::Sheep,
            self::Pig,
            self::Cow,
            self::Horse,
        ];
    }

    /**
     * Get the two guard dog species protecting against predators.
     *
     * @return list<self>
     */
    public static function guardDogs(): array
    {
        return [
            self::SmallDog,
            self::BigDog,
        ];
    }

    /**
     * Determine whether this animal is a guard dog.
     */
    public function isGuardDog(): bool
    {
        return in_array($this, self::guardDogs(), true);
    }

    /**
     * Get the total pool limit for the animal in the bank.
     */
    public function bankLimit(): int
    {
        return match ($this) {
            self::Rabbit => 60,
            self::Sheep => 24,
            self::Pig => 20,
            self::Cow => 12,
            self::Horse => 6,
            self::SmallDog => 4,
            self::BigDog => 2,
        };
    }

    /**
     * Get the animal's value expressed in rabbits.
     */
    public function rabbitValue(): int
    {
        return match ($this) {
            self::Rabbit => 1,
            self::Sheep => 6,
            self::Pig => 12,
            self::Cow => 36,
            self::Horse => 72,
            self::SmallDog => 6,
            self::BigDog => 36,
        };
    }

    /**
     * Get the Polish display label for the animal.
     */
    public function label(): string
    {
        return match ($this) {
            self::Rabbit => 'Królik',
            self::Sheep => 'Owca',
            self::Pig => 'Świnia',
            self::Cow => 'Krowa',
            self::Horse => 'Koń',
            self::SmallDog => 'Mały pies',
            self::BigDog => 'Duży pies',
        };
    }
}

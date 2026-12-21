<?php

namespace App\Domain\Game\Enums;

enum DieFace: string
{
    case Rabbit = 'rabbit';
    case Sheep = 'sheep';
    case Pig = 'pig';
    case Cow = 'cow';
    case Horse = 'horse';
    case Fox = 'fox';
    case Wolf = 'wolf';

    /**
     * Map the die face to the corresponding Animal enum, or null for predators.
     */
    public function toAnimal(): ?Animal
    {
        return match ($this) {
            self::Rabbit => Animal::Rabbit,
            self::Sheep => Animal::Sheep,
            self::Pig => Animal::Pig,
            self::Cow => Animal::Cow,
            self::Horse => Animal::Horse,
            self::Fox, self::Wolf => null,
        };
    }

    /**
     * Get the Polish display label for the die face.
     */
    public function label(): string
    {
        return match ($this) {
            self::Rabbit => 'Królik',
            self::Sheep => 'Owca',
            self::Pig => 'Świnia',
            self::Cow => 'Krowa',
            self::Horse => 'Koń',
            self::Fox => 'Lis',
            self::Wolf => 'Wilk',
        };
    }

    /**
     * Get the exact 12-face distribution of the green die.
     *
     * @return list<self>
     */
    public static function greenDieFaces(): array
    {
        return [
            self::Rabbit,
            self::Rabbit,
            self::Rabbit,
            self::Rabbit,
            self::Rabbit,
            self::Rabbit,
            self::Sheep,
            self::Sheep,
            self::Sheep,
            self::Pig,
            self::Cow,
            self::Wolf,
        ];
    }

    /**
     * Get the exact 12-face distribution of the red die.
     *
     * @return list<self>
     */
    public static function redDieFaces(): array
    {
        return [
            self::Rabbit,
            self::Rabbit,
            self::Rabbit,
            self::Rabbit,
            self::Rabbit,
            self::Rabbit,
            self::Sheep,
            self::Sheep,
            self::Pig,
            self::Pig,
            self::Horse,
            self::Fox,
        ];
    }
}

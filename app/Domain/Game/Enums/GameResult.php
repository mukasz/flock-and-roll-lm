<?php

namespace App\Domain\Game\Enums;

enum GameResult: string
{
    case Win = 'win';
    case Loss = 'loss';
    case Draw = 'draw';

    /**
     * Get the Polish display label for the game result.
     */
    public function label(): string
    {
        return match ($this) {
            self::Win => 'Wygrana',
            self::Loss => 'Przegrana',
            self::Draw => 'Remis',
        };
    }
}

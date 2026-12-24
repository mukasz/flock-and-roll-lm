<?php

namespace App\Domain\Game\Enums;

enum BotDifficulty: string
{
    case Easy = 'easy';

    /**
     * Get the Polish display label for the bot difficulty level.
     */
    public function label(): string
    {
        return match ($this) {
            self::Easy => 'Łatwy',
        };
    }
}

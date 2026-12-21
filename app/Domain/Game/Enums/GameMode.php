<?php

namespace App\Domain\Game\Enums;

enum GameMode: string
{
    case Single = 'single';
    case Ai = 'ai';
    case Pvp = 'pvp';

    /**
     * Get the Polish display label for the game mode.
     */
    public function label(): string
    {
        return match ($this) {
            self::Single => 'Gra solo',
            self::Ai => 'Z komputerem',
            self::Pvp => 'PvP (2–5 graczy)',
        };
    }
}

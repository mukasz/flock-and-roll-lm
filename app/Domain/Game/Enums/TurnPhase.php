<?php

namespace App\Domain\Game\Enums;

enum TurnPhase: string
{
    case Trade = 'trade';
    case Roll = 'roll';

    /**
     * Get the Polish display label for the turn phase.
     */
    public function label(): string
    {
        return match ($this) {
            self::Trade => 'Wymiana',
            self::Roll => 'Rzut kostkami',
        };
    }
}

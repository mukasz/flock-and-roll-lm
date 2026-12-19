<?php

namespace App\Domain\Game\Enums;

enum GameStatus: string
{
    case Waiting = 'waiting';
    case InProgress = 'in_progress';
    case Finished = 'finished';
    case Abandoned = 'abandoned';

    /**
     * Get the Polish display label for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::Waiting => 'Oczekująca',
            self::InProgress => 'W trakcie',
            self::Finished => 'Zakończona',
            self::Abandoned => 'Porzucona',
        };
    }

    /**
     * Determine whether the game status represents an active (non-archived) game.
     */
    public function isActive(): bool
    {
        return in_array($this, [self::Waiting, self::InProgress], true);
    }
}

<?php

namespace App\Domain\Game\Exceptions;

use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use DomainException;

class CannotJoinGameException extends DomainException
{
    /**
     * Create an exception when no room exists for the given invite code.
     */
    public static function notFound(): self
    {
        return new self('Nie znaleziono pokoju o podanym kodzie.');
    }

    /**
     * Create an exception when the room's mode does not support joining via link.
     */
    public static function forMode(GameMode $mode): self
    {
        return new self("Do tego trybu gry ({$mode->label()}) nie można dołączyć przez link.");
    }

    /**
     * Create an exception when the room is not accepting new players in its current status.
     */
    public static function forStatus(GameStatus $status): self
    {
        return new self("Nie można dołączyć do gry w statusie '{$status->label()}'.");
    }

    /**
     * Create an exception when the room has already reached its player limit.
     */
    public static function roomFull(int $maxPlayers): self
    {
        return new self("Pokój jest pełny (maksymalnie {$maxPlayers} graczy).");
    }

    /**
     * Create an exception when a user tries to rejoin a waiting room they already left.
     */
    public static function alreadyLeft(): self
    {
        return new self('Opuściłeś już ten pokój i nie możesz do niego wrócić.');
    }
}

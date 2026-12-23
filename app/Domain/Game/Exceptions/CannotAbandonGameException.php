<?php

namespace App\Domain\Game\Exceptions;

use App\Domain\Game\Enums\GameStatus;
use DomainException;

class CannotAbandonGameException extends DomainException
{
    /**
     * Create an exception when a game cannot be abandoned in its current status.
     */
    public static function forStatus(GameStatus $status): self
    {
        return new self("Nie można opuścić gry w statusie '{$status->value}'.");
    }

    /**
     * Create an exception when a participant attempts to abandon a game they already left.
     */
    public static function playerAlreadyAbandoned(): self
    {
        return new self('Już opuściłeś tę grę.');
    }
}

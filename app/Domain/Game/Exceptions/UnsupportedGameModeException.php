<?php

namespace App\Domain\Game\Exceptions;

use App\Domain\Game\Enums\GameMode;
use DomainException;

class UnsupportedGameModeException extends DomainException
{
    /**
     * Create an exception for an unsupported game mode.
     */
    public static function forMode(GameMode $mode): self
    {
        return new self("Tryb gry '{$mode->value}' nie jest obecnie obsługiwany.");
    }
}

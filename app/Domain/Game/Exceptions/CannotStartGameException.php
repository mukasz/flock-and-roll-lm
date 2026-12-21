<?php

namespace App\Domain\Game\Exceptions;

use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use DomainException;

class CannotStartGameException extends DomainException
{
    /**
     * Create an exception when the room's mode does not support manual game start.
     */
    public static function forMode(GameMode $mode): self
    {
        return new self("Tego trybu gry ({$mode->label()}) nie można uruchomić ręcznie.");
    }

    /**
     * Create an exception when the game is not waiting to start.
     */
    public static function forStatus(GameStatus $status): self
    {
        return new self("Nie można rozpocząć gry w statusie '{$status->label()}'.");
    }

    /**
     * Create an exception when a non-host participant tries to start the room.
     */
    public static function onlyHost(): self
    {
        return new self('Tylko host (miejsce 1) może rozpocząć grę.');
    }

    /**
     * Create an exception when there are fewer than the minimum required players.
     */
    public static function notEnoughPlayers(int $minPlayers = 2): self
    {
        return new self("Do rozpoczęcia gry potrzeba co najmniej {$minPlayers} graczy.");
    }

    /**
     * Create an exception when the room exceeds the maximum supported player count.
     */
    public static function tooManyPlayers(int $maxPlayers = 5): self
    {
        return new self("Gra obsługuje maksymalnie {$maxPlayers} graczy.");
    }
}

<?php

namespace App\Domain\Game\Exceptions;

use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use DomainException;

class CannotAdvancePhaseException extends DomainException
{
    /**
     * Create an exception when a game cannot advance phases in its current status.
     */
    public static function forStatus(GameStatus $status): self
    {
        return new self("Nie można wykonać ruchu w grze o statusie '{$status->value}'.");
    }

    /**
     * Create an exception when an action is attempted during an unexpected turn phase.
     */
    public static function forPhase(TurnPhase $expected, TurnPhase $actual): self
    {
        return new self("Oczekiwano fazy '{$expected->value}', aktualna faza to '{$actual->value}'.");
    }

    /**
     * Create an exception when a player attempts to act out of turn.
     */
    public static function notPlayerTurn(): self
    {
        return new self('To nie jest Twoja tura.');
    }

    /**
     * Create an exception when a player who already has a game result attempts to act.
     */
    public static function playerAlreadyFinished(): self
    {
        return new self('Zakończyłeś już udział w tej grze.');
    }
}

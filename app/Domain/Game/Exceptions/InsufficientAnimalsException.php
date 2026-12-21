<?php

namespace App\Domain\Game\Exceptions;

use App\Domain\Game\Enums\Animal;
use DomainException;

class InsufficientAnimalsException extends DomainException
{
    /**
     * Create an exception when the bank does not have enough animals of a species.
     */
    public static function inBank(Animal $animal, int $requested, int $available): self
    {
        return new self(
            "Brak wystarczającej liczby zwierząt w banku ({$animal->label()}): żądano {$requested}, dostępnych {$available}."
        );
    }

    /**
     * Create an exception when a player's herd does not have enough animals of a species.
     */
    public static function inHerd(int $seat, Animal $animal, int $requested, int $available): self
    {
        return new self(
            "Gracz na miejscu {$seat} nie ma wystarczającej liczby zwierząt ({$animal->label()}): żądano {$requested}, posiadanych {$available}."
        );
    }
}

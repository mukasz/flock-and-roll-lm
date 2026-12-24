<?php

namespace App\Domain\Game\Exceptions;

use App\Domain\Game\Enums\Animal;
use DomainException;

class InvalidTradeException extends DomainException
{
    /**
     * Create an exception when a trade offer does not contain animals on both sides.
     */
    public static function emptyTrade(): self
    {
        return new self('Wymiana musi zawierać co najmniej jedno zwierzę oddawane i jedno otrzymywane.');
    }

    /**
     * Create an exception when the trade payload has an invalid structure.
     */
    public static function invalidPayload(): self
    {
        return new self('Niepoprawny format danych wymiany.');
    }

    /**
     * Create an exception when an unknown animal key is provided in a trade.
     */
    public static function invalidAnimal(string $animal): self
    {
        return new self("Nieznany gatunek zwierzęcia w wymianie: '{$animal}'.");
    }

    /**
     * Create an exception when an animal quantity is not a non-negative integer.
     */
    public static function invalidQuantity(string $animal, mixed $quantity): self
    {
        $rendered = is_scalar($quantity) ? (string) $quantity : get_debug_type($quantity);

        return new self("Niepoprawna liczba sztuk dla gatunku '{$animal}': {$rendered}.");
    }

    /**
     * Create an exception when the same animal species appears on both sides of a trade.
     */
    public static function overlappingSpecies(Animal $animal): self
    {
        return new self("Nie można jednocześnie oddawać i otrzymywać tego samego gatunku ({$animal->label()}).");
    }

    /**
     * Create an exception when the total rabbit value of given and received animals differs.
     */
    public static function unbalanced(int $givenValue, int $receivedValue): self
    {
        return new self(
            "Nierówny bilans wymiany w królikach: oddawane {$givenValue}, otrzymywane {$receivedValue}."
        );
    }

    /**
     * Create an exception when a farm animal downgrade is not a single-step 1-unit exchange.
     */
    public static function invalidDowngrade(): self
    {
        return new self(
            'Rozmienienie w dół jest dozwolone tylko o jeden poziom dla 1 szt.: 1× Koń → 2× Krowa, 1× Krowa → 3× Świnia, 1× Świnia → 2× Owca lub 1× Owca → 6× Królik.'
        );
    }
}

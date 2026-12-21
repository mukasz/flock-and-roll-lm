<?php

namespace App\Domain\Game\DTO;

use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Exceptions\InsufficientAnimalsException;
use InvalidArgumentException;

class GameState
{
    /**
     * Farm animal species required (at least 1 each) to win the game.
     *
     * @var list<Animal>
     */
    public const VICTORY_ANIMALS = [
        Animal::Rabbit,
        Animal::Sheep,
        Animal::Pig,
        Animal::Cow,
        Animal::Horse,
    ];

    /**
     * @param  array<string, int>  $bank
     * @param  array<int, array<string, int>>  $seats
     * @param  array<string, mixed>  $extra
     */
    private function __construct(
        private array $bank,
        private array $seats,
        private mixed $lastRoll = null,
        private array $extra = [],
    ) {}

    /**
     * Create an initial game state with a full bank and one starting rabbit per seat.
     *
     * @param  list<int>  $seats
     */
    public static function initial(array $seats): self
    {
        if ($seats === []) {
            throw new InvalidArgumentException('Lista miejsc w grze nie może być pusta.');
        }

        $normalizedSeats = [];

        foreach ($seats as $seat) {
            if ($seat < 1) {
                throw new InvalidArgumentException('Numer miejsca w grze musi być dodatnią liczbą całkowitą.');
            }

            if (array_key_exists($seat, $normalizedSeats)) {
                throw new InvalidArgumentException("Zduplikowany numer miejsca w grze: {$seat}.");
            }

            $normalizedSeats[$seat] = self::emptyPool();
        }

        $bank = [];

        foreach (Animal::cases() as $animal) {
            $bank[$animal->value] = $animal->bankLimit();
        }

        $state = new self(
            bank: $bank,
            seats: $normalizedSeats,
            lastRoll: null,
        );

        foreach (array_keys($normalizedSeats) as $seat) {
            $state->transferFromBank($seat, Animal::Rabbit, 1);
        }

        return $state;
    }

    /**
     * Hydrate a GameState DTO from the persisted games.state JSONB array.
     *
     * @param  array<string, mixed>  $state
     */
    public static function fromArray(array $state): self
    {
        $rawBank = is_array($state['bank'] ?? null) ? $state['bank'] : [];
        $bank = self::normalizePool($rawBank);

        $rawSeats = is_array($state['seats'] ?? null) ? $state['seats'] : [];
        $seats = [];

        foreach ($rawSeats as $seatKey => $rawHerd) {
            if (! is_array($rawHerd)) {
                continue;
            }

            $seats[(int) $seatKey] = self::normalizePool($rawHerd);
        }

        $lastRoll = $state['last_roll'] ?? null;

        $extra = $state;
        unset($extra['bank'], $extra['seats'], $extra['last_roll']);

        return new self(
            bank: $bank,
            seats: $seats,
            lastRoll: $lastRoll,
            extra: $extra,
        );
    }

    /**
     * Serialize the game state back into a JSONB-ready array.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $serializedSeats = [];

        foreach ($this->seats as $seat => $herd) {
            $serializedSeats[(string) $seat] = $herd;
        }

        return array_merge(
            [
                'last_roll' => $this->lastRoll,
                'bank' => $this->bank,
                'seats' => $serializedSeats,
            ],
            $this->extra,
        );
    }

    /**
     * Get the remaining count of the given animal in the bank.
     */
    public function bankCount(Animal $animal): int
    {
        return $this->bank[$animal->value] ?? 0;
    }

    /**
     * Determine whether the given seat exists in the game state.
     */
    public function hasSeat(int $seat): bool
    {
        return array_key_exists($seat, $this->seats);
    }

    /**
     * Add a new seat with an empty herd and transfer one starting rabbit from the bank.
     */
    public function addSeat(int $seat): void
    {
        if ($seat < 1) {
            throw new InvalidArgumentException('Numer miejsca w grze musi być dodatnią liczbą całkowitą.');
        }

        if (array_key_exists($seat, $this->seats)) {
            throw new InvalidArgumentException("Zduplikowany numer miejsca w grze: {$seat}.");
        }

        $this->seats[$seat] = self::emptyPool();
        $this->transferFromBank($seat, Animal::Rabbit, 1);
    }

    /**
     * Remove a seat from the game state after returning all of its animals to the bank.
     */
    public function removeSeat(int $seat): void
    {
        $this->assertSeatExists($seat);

        foreach (Animal::cases() as $animal) {
            $count = $this->seats[$seat][$animal->value] ?? 0;

            if ($count > 0) {
                $this->transferToBank($seat, $animal, $count);
            }
        }

        unset($this->seats[$seat]);
    }

    /**
     * Count how many distinct victory farm animal species the given seat owns (at least 1 each).
     */
    public function farmSpeciesCount(int $seat): int
    {
        $this->assertSeatExists($seat);

        $count = 0;

        foreach (self::VICTORY_ANIMALS as $animal) {
            if (($this->seats[$seat][$animal->value] ?? 0) >= 1) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Determine whether the given seat owns at least one of every farm animal required to win.
     */
    public function hasWinningHerd(int $seat): bool
    {
        $this->assertSeatExists($seat);

        return $this->farmSpeciesCount($seat) === count(self::VICTORY_ANIMALS);
    }

    /**
     * Get the count of the given animal owned by the given seat.
     */
    public function herdCount(int $seat, Animal $animal): int
    {
        $this->assertSeatExists($seat);

        return $this->seats[$seat][$animal->value] ?? 0;
    }

    /**
     * Get all animal counts currently in the bank.
     *
     * @return array<string, int>
     */
    public function bank(): array
    {
        return $this->bank;
    }

    /**
     * Get all animal counts currently owned by the given seat.
     *
     * @return array<string, int>
     */
    public function herd(int $seat): array
    {
        $this->assertSeatExists($seat);

        return $this->seats[$seat];
    }

    /**
     * Atomically transfer animals from the bank to a player's herd.
     *
     * Returns the actual number of animals transferred.
     */
    public function transferFromBank(int $seat, Animal $animal, int $amount, bool $allowPartial = false): int
    {
        $this->assertNonNegativeAmount($amount);
        $this->assertSeatExists($seat);

        if ($amount === 0) {
            return 0;
        }

        $available = $this->bank[$animal->value] ?? 0;

        if (! $allowPartial && $available < $amount) {
            throw InsufficientAnimalsException::inBank($animal, $amount, $available);
        }

        $moved = $allowPartial ? min($amount, $available) : $amount;

        $this->bank[$animal->value] = $available - $moved;
        $this->seats[$seat][$animal->value] = ($this->seats[$seat][$animal->value] ?? 0) + $moved;

        return $moved;
    }

    /**
     * Atomically transfer animals from a player's herd back to the bank.
     *
     * Returns the number of animals transferred.
     */
    public function transferToBank(int $seat, Animal $animal, int $amount): int
    {
        $this->assertNonNegativeAmount($amount);
        $this->assertSeatExists($seat);

        if ($amount === 0) {
            return 0;
        }

        $available = $this->seats[$seat][$animal->value] ?? 0;

        if ($available < $amount) {
            throw InsufficientAnimalsException::inHerd($seat, $animal, $amount, $available);
        }

        $this->seats[$seat][$animal->value] = $available - $amount;
        $this->bank[$animal->value] = ($this->bank[$animal->value] ?? 0) + $amount;

        return $amount;
    }

    /**
     * Get the last recorded dice roll, if any.
     */
    public function lastRoll(): mixed
    {
        return $this->lastRoll;
    }

    /**
     * Set the last recorded dice roll.
     *
     * @param  array{green: string, red: string, seat: int, turn: int}  $lastRoll
     */
    public function setLastRoll(array $lastRoll): void
    {
        $this->lastRoll = $lastRoll;
    }

    /**
     * Get the persisted event log entries.
     *
     * @return list<array<string, mixed>>
     */
    public function log(): array
    {
        $rawLog = $this->extra['log'] ?? [];

        if (! is_array($rawLog)) {
            return [];
        }

        $entries = [];

        foreach ($rawLog as $entry) {
            if (is_array($entry)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Append a structured entry to the game event log.
     *
     * @param  array<string, mixed>  $entry
     */
    public function appendLog(array $entry): void
    {
        $log = $this->log();
        $log[] = $entry;
        $this->extra['log'] = $log;
    }

    /**
     * @return array<string, int>
     */
    private static function emptyPool(): array
    {
        $pool = [];

        foreach (Animal::cases() as $animal) {
            $pool[$animal->value] = 0;
        }

        return $pool;
    }

    /**
     * @param  array<mixed, mixed>  $rawPool
     * @return array<string, int>
     */
    private static function normalizePool(array $rawPool): array
    {
        $pool = self::emptyPool();

        foreach (Animal::cases() as $animal) {
            $value = $rawPool[$animal->value] ?? 0;
            $pool[$animal->value] = is_int($value) ? $value : 0;
        }

        return $pool;
    }

    private function assertNonNegativeAmount(int $amount): void
    {
        if ($amount < 0) {
            throw new InvalidArgumentException('Liczba transferowanych zwierząt nie może być ujemna.');
        }
    }

    private function assertSeatExists(int $seat): void
    {
        if (! array_key_exists($seat, $this->seats)) {
            throw new InvalidArgumentException("Nie znaleziono gracza na miejscu {$seat} w stanie gry.");
        }
    }
}

<?php

namespace App\Domain\Game\Services;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Exceptions\CannotAdvancePhaseException;
use App\Domain\Game\Exceptions\InsufficientAnimalsException;
use App\Domain\Game\Exceptions\InvalidTradeException;
use App\Models\Game;
use App\Models\GamePlayer;
use Illuminate\Support\Facades\DB;

class TradeService
{
    /**
     * Canonical upward and guard-dog quick trade offers.
     *
     * @var list<array{id: string, give: Animal, give_count: int, receive: Animal, receive_count: int}>
     */
    public const QUICK_TRADES = [
        ['id' => '6_rabbit_to_1_sheep', 'give' => Animal::Rabbit, 'give_count' => 6, 'receive' => Animal::Sheep, 'receive_count' => 1],
        ['id' => '6_rabbit_to_1_small_dog', 'give' => Animal::Rabbit, 'give_count' => 6, 'receive' => Animal::SmallDog, 'receive_count' => 1],
        ['id' => '2_sheep_to_1_pig', 'give' => Animal::Sheep, 'give_count' => 2, 'receive' => Animal::Pig, 'receive_count' => 1],
        ['id' => '3_pig_to_1_cow', 'give' => Animal::Pig, 'give_count' => 3, 'receive' => Animal::Cow, 'receive_count' => 1],
        ['id' => '1_cow_to_1_big_dog', 'give' => Animal::Cow, 'give_count' => 1, 'receive' => Animal::BigDog, 'receive_count' => 1],
        ['id' => '2_cow_to_1_horse', 'give' => Animal::Cow, 'give_count' => 2, 'receive' => Animal::Horse, 'receive_count' => 1],
    ];

    /**
     * Return quick trade offers the player can currently afford and the bank can fulfill.
     *
     * @return list<array{
     *     id: string,
     *     give: array<string, int>,
     *     receive: array<string, int>,
     *     give_animal: Animal,
     *     give_count: int,
     *     receive_animal: Animal,
     *     receive_count: int
     * }>
     */
    public function availableQuickTrades(GameState $state, int $seat): array
    {
        if (! $state->hasSeat($seat)) {
            return [];
        }

        $available = [];

        foreach (self::QUICK_TRADES as $rule) {
            $giveAnimal = $rule['give'];
            $giveCount = $rule['give_count'];
            $receiveAnimal = $rule['receive'];
            $receiveCount = $rule['receive_count'];

            if ($state->herdCount($seat, $giveAnimal) < $giveCount) {
                continue;
            }

            if ($state->bankCount($receiveAnimal) < $receiveCount) {
                continue;
            }

            $available[] = [
                'id' => $rule['id'],
                'give' => [$giveAnimal->value => $giveCount],
                'receive' => [$receiveAnimal->value => $receiveCount],
                'give_animal' => $giveAnimal,
                'give_count' => $giveCount,
                'receive_animal' => $receiveAnimal,
                'receive_count' => $receiveCount,
            ];
        }

        return $available;
    }

    /**
     * Execute a bank trade inside a DB transaction with lockForUpdate() and advance phase to roll.
     *
     * @param  array<mixed, mixed>  $give
     * @param  array<mixed, mixed>  $receive
     * @return array{
     *     skipped: bool,
     *     give: array<string, int>,
     *     receive: array<string, int>,
     *     summary: string
     * }
     *
     * @throws CannotAdvancePhaseException
     * @throws InvalidTradeException
     * @throws InsufficientAnimalsException
     */
    public function trade(Game $game, GamePlayer $player, array $give, array $receive, bool $advancePhase = true): array
    {
        return DB::transaction(function () use ($game, $player, $give, $receive, $advancePhase): array {
            $lockedGame = $this->lockGame($game->id);
            $lockedPlayer = $this->findPlayer($lockedGame, $player->id);

            $this->ensureCanTrade($lockedGame, $lockedPlayer);

            $normalizedGive = $this->normalizeSide($give);
            $normalizedReceive = $this->normalizeSide($receive);

            $this->assertNoOverlap($normalizedGive, $normalizedReceive);
            $this->assertBalanced($normalizedGive, $normalizedReceive);
            $this->assertValidDowngrade($normalizedGive, $normalizedReceive);

            $state = GameState::fromArray($lockedGame->state ?? []);
            $seat = $lockedPlayer->seat;

            $this->assertAvailability($state, $seat, $normalizedGive, $normalizedReceive);
            $this->applyTrade($state, $seat, $normalizedGive, $normalizedReceive);

            $summary = $this->buildTradeSummary(
                turn: $lockedGame->turn_count,
                seat: $seat,
                give: $normalizedGive,
                receive: $normalizedReceive,
            );

            $state->appendLog([
                'turn' => $lockedGame->turn_count,
                'seat' => $seat,
                'type' => 'trade',
                'give' => $normalizedGive,
                'receive' => $normalizedReceive,
                'summary' => $summary,
            ]);

            $attributes = [
                'state' => $state->toArray(),
            ];

            if ($advancePhase) {
                $attributes['phase'] = TurnPhase::Roll;
            }

            $lockedGame->update($attributes);

            return [
                'skipped' => false,
                'give' => $normalizedGive,
                'receive' => $normalizedReceive,
                'summary' => $summary,
            ];
        });
    }

    /**
     * Skip the trade phase inside a DB transaction with lockForUpdate() and advance phase to roll.
     *
     * @return array{
     *     skipped: bool,
     *     give: array<string, int>,
     *     receive: array<string, int>,
     *     summary: string
     * }
     *
     * @throws CannotAdvancePhaseException
     */
    public function skip(Game $game, GamePlayer $player): array
    {
        return DB::transaction(function () use ($game, $player): array {
            $lockedGame = $this->lockGame($game->id);
            $lockedPlayer = $this->findPlayer($lockedGame, $player->id);

            $this->ensureCanTrade($lockedGame, $lockedPlayer);

            $state = GameState::fromArray($lockedGame->state ?? []);
            $seat = $lockedPlayer->seat;

            $summary = $this->buildSkipSummary(
                turn: $lockedGame->turn_count,
                seat: $seat,
            );

            $state->appendLog([
                'turn' => $lockedGame->turn_count,
                'seat' => $seat,
                'type' => 'trade_skip',
                'summary' => $summary,
            ]);

            $lockedGame->update([
                'phase' => TurnPhase::Roll,
                'state' => $state->toArray(),
            ]);

            return [
                'skipped' => true,
                'give' => [],
                'receive' => [],
                'summary' => $summary,
            ];
        });
    }

    /**
     * Fetch and pessimistically lock the game row.
     */
    private function lockGame(int $gameId): Game
    {
        return Game::query()
            ->whereKey($gameId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Fetch the participant record belonging to the locked game.
     */
    private function findPlayer(Game $game, int $playerId): GamePlayer
    {
        return $game->players()
            ->whereKey($playerId)
            ->firstOrFail();
    }

    /**
     * Ensure the game and player are eligible to execute or skip a trade.
     *
     * @throws CannotAdvancePhaseException
     */
    private function ensureCanTrade(Game $game, GamePlayer $player): void
    {
        if ($game->status !== GameStatus::InProgress) {
            throw CannotAdvancePhaseException::forStatus($game->status);
        }

        if ($player->result !== null) {
            throw CannotAdvancePhaseException::playerAlreadyFinished();
        }

        if ($game->current_seat !== $player->seat) {
            throw CannotAdvancePhaseException::notPlayerTurn();
        }

        if ($game->phase !== TurnPhase::Trade) {
            throw CannotAdvancePhaseException::forPhase(TurnPhase::Trade, $game->phase);
        }
    }

    /**
     * Validate and normalize one side of a trade offer.
     *
     * @param  array<mixed, mixed>  $items
     * @return array<string, int>
     *
     * @throws InvalidTradeException
     */
    private function normalizeSide(array $items): array
    {
        $normalized = [];

        foreach ($items as $animalValue => $quantity) {
            if (! is_string($animalValue)) {
                throw InvalidTradeException::invalidPayload();
            }

            $animal = Animal::tryFrom($animalValue);

            if ($animal === null) {
                throw InvalidTradeException::invalidAnimal($animalValue);
            }

            if (! is_int($quantity) || $quantity < 0) {
                throw InvalidTradeException::invalidQuantity($animalValue, $quantity);
            }

            if ($quantity === 0) {
                continue;
            }

            $normalized[$animal->value] = $quantity;
        }

        if ($normalized === []) {
            throw InvalidTradeException::emptyTrade();
        }

        return $normalized;
    }

    /**
     * Ensure no animal species appears simultaneously on both sides of the trade.
     *
     * @param  array<string, int>  $give
     * @param  array<string, int>  $receive
     *
     * @throws InvalidTradeException
     */
    private function assertNoOverlap(array $give, array $receive): void
    {
        foreach (array_keys($give) as $animalValue) {
            if (array_key_exists($animalValue, $receive)) {
                throw InvalidTradeException::overlappingSpecies(Animal::from($animalValue));
            }
        }
    }

    /**
     * Ensure the total rabbit value of offered and requested animals matches exactly.
     *
     * @param  array<string, int>  $give
     * @param  array<string, int>  $receive
     *
     * @throws InvalidTradeException
     */
    private function assertBalanced(array $give, array $receive): void
    {
        $givenValue = $this->calculateRabbitValue($give);
        $receivedValue = $this->calculateRabbitValue($receive);

        if ($givenValue !== $receivedValue) {
            throw InvalidTradeException::unbalanced($givenValue, $receivedValue);
        }
    }

    /**
     * Restrict farm-animal downgrades to exact single-step 1-unit pairs.
     *
     * Guard dog trades and upgrades remain unaffected.
     *
     * @param  array<string, int>  $give
     * @param  array<string, int>  $receive
     *
     * @throws InvalidTradeException
     */
    private function assertValidDowngrade(array $give, array $receive): void
    {
        if ($this->involvesGuardDog($give, $receive)) {
            return;
        }

        if ($this->maxRabbitValue($give) <= $this->maxRabbitValue($receive)) {
            return;
        }

        if (count($give) !== 1 || count($receive) !== 1) {
            throw InvalidTradeException::invalidDowngrade();
        }

        $giveAnimalValue = array_key_first($give);
        $receiveAnimalValue = array_key_first($receive);
        $giveCount = $give[$giveAnimalValue];
        $receiveCount = $receive[$receiveAnimalValue];

        $target = Animal::from($giveAnimalValue)->downgradeTarget();

        if (
            $giveCount !== 1
            || $target === null
            || $target['animal'] !== Animal::from($receiveAnimalValue)
            || $target['count'] !== $receiveCount
        ) {
            throw InvalidTradeException::invalidDowngrade();
        }
    }

    /**
     * Determine whether any animal on either side of the trade is a guard dog.
     *
     * @param  array<string, int>  $give
     * @param  array<string, int>  $receive
     */
    private function involvesGuardDog(array $give, array $receive): bool
    {
        foreach (array_merge(array_keys($give), array_keys($receive)) as $animalValue) {
            if (Animal::from($animalValue)->isGuardDog()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return the highest single-unit rabbit value among the given animals.
     *
     * @param  array<string, int>  $items
     */
    private function maxRabbitValue(array $items): int
    {
        $max = 0;

        foreach (array_keys($items) as $animalValue) {
            $value = Animal::from($animalValue)->rabbitValue();

            if ($value > $max) {
                $max = $value;
            }
        }

        return $max;
    }

    /**
     * Sum the value of the given animals expressed in rabbits.
     *
     * @param  array<string, int>  $items
     */
    private function calculateRabbitValue(array $items): int
    {
        $total = 0;

        foreach ($items as $animalValue => $quantity) {
            $total += Animal::from($animalValue)->rabbitValue() * $quantity;
        }

        return $total;
    }

    /**
     * Verify both player herd and bank pool availability before mutating state.
     *
     * @param  array<string, int>  $give
     * @param  array<string, int>  $receive
     *
     * @throws InsufficientAnimalsException
     */
    private function assertAvailability(GameState $state, int $seat, array $give, array $receive): void
    {
        foreach ($give as $animalValue => $amount) {
            $animal = Animal::from($animalValue);
            $available = $state->herdCount($seat, $animal);

            if ($available < $amount) {
                throw InsufficientAnimalsException::inHerd($seat, $animal, $amount, $available);
            }
        }

        foreach ($receive as $animalValue => $amount) {
            $animal = Animal::from($animalValue);
            $available = $state->bankCount($animal);

            if ($available < $amount) {
                throw InsufficientAnimalsException::inBank($animal, $amount, $available);
            }
        }
    }

    /**
     * Atomically transfer offered animals to the bank and requested animals to the player.
     *
     * @param  array<string, int>  $give
     * @param  array<string, int>  $receive
     */
    private function applyTrade(GameState $state, int $seat, array $give, array $receive): void
    {
        foreach ($give as $animalValue => $amount) {
            $state->transferToBank($seat, Animal::from($animalValue), $amount);
        }

        foreach ($receive as $animalValue => $amount) {
            $state->transferFromBank($seat, Animal::from($animalValue), $amount, allowPartial: false);
        }
    }

    /**
     * Build a human-readable Polish summary of a completed trade for the event log.
     *
     * @param  array<string, int>  $give
     * @param  array<string, int>  $receive
     */
    private function buildTradeSummary(int $turn, int $seat, array $give, array $receive): string
    {
        $givenList = $this->formatAnimalCounts($give);
        $receivedList = $this->formatAnimalCounts($receive);

        return "Tura {$turn} (Miejsce {$seat}): Wymiana — oddano: {$givenList}; otrzymano: {$receivedList}.";
    }

    /**
     * Build a human-readable Polish summary when the trade phase is skipped.
     */
    private function buildSkipSummary(int $turn, int $seat): string
    {
        return "Tura {$turn} (Miejsce {$seat}): Pominięto fazę handlu.";
    }

    /**
     * Format an animal-value => count map as a Polish string.
     *
     * @param  array<string, int>  $counts
     */
    private function formatAnimalCounts(array $counts): string
    {
        $items = [];

        foreach ($counts as $animalValue => $count) {
            $animal = Animal::from($animalValue);
            $items[] = "{$count}× {$animal->label()}";
        }

        return implode(', ', $items);
    }
}

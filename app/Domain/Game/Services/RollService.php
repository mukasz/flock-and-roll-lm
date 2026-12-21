<?php

namespace App\Domain\Game\Services;

use App\Domain\Game\Contracts\DiceRoller;
use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\DieFace;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Exceptions\CannotAdvancePhaseException;
use App\Models\Game;
use App\Models\GamePlayer;
use Illuminate\Support\Facades\DB;

class RollService
{
    /**
     * Species lost to a wolf attack when the player has no big dog.
     *
     * Per SUP-22: rabbits, horses, and small dogs remain safe.
     *
     * @var list<Animal>
     */
    private const WOLF_VULNERABLE_ANIMALS = [
        Animal::Sheep,
        Animal::Pig,
        Animal::Cow,
    ];

    public function __construct(
        private readonly DiceRoller $diceRoller = new RandomDiceRoller,
    ) {}

    /**
     * Execute a dice roll, breeding, predator resolution, and event logging inside a DB transaction.
     *
     * Order of resolution (per SUP-22): breeding FIRST, predators SECOND.
     *
     * @param  array{green: DieFace, red: DieFace}|null  $forcedRoll
     * @return array{
     *     green: DieFace,
     *     red: DieFace,
     *     gains: array<string, int>,
     *     losses: array<string, int>,
     *     dogs_used: array<string, int>,
     *     summary: string
     * }
     *
     * @throws CannotAdvancePhaseException
     */
    public function roll(Game $game, GamePlayer $player, ?array $forcedRoll = null): array
    {
        return DB::transaction(function () use ($game, $player, $forcedRoll): array {
            $lockedGame = $this->lockGame($game->id);
            $lockedPlayer = $this->findPlayer($lockedGame, $player->id);

            $this->ensureCanRoll($lockedGame, $lockedPlayer);

            $faces = $forcedRoll ?? $this->diceRoller->roll();
            $green = $faces['green'];
            $red = $faces['red'];

            $state = GameState::fromArray($lockedGame->state ?? []);
            $seat = $lockedPlayer->seat;

            $gains = $this->applyBreeding($state, $seat, $green, $red);
            [$losses, $dogsUsed] = $this->applyPredators($state, $seat, $green, $red);

            $summary = $this->buildSummary(
                turn: $lockedGame->turn_count,
                seat: $seat,
                green: $green,
                red: $red,
                gains: $gains,
                losses: $losses,
                dogsUsed: $dogsUsed,
            );

            $state->setLastRoll([
                'green' => $green->value,
                'red' => $red->value,
                'seat' => $seat,
                'turn' => $lockedGame->turn_count,
            ]);

            $state->appendLog([
                'turn' => $lockedGame->turn_count,
                'seat' => $seat,
                'type' => 'roll',
                'green' => $green->value,
                'red' => $red->value,
                'gains' => $gains,
                'losses' => $losses,
                'dogs_used' => $dogsUsed,
                'summary' => $summary,
            ]);

            $lockedGame->update([
                'state' => $state->toArray(),
            ]);

            return [
                'green' => $green,
                'red' => $red,
                'gains' => $gains,
                'losses' => $losses,
                'dogs_used' => $dogsUsed,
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
     * Ensure the game and player are eligible to execute a roll.
     *
     * @throws CannotAdvancePhaseException
     */
    private function ensureCanRoll(Game $game, GamePlayer $player): void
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

        if ($game->phase !== TurnPhase::Roll) {
            throw CannotAdvancePhaseException::forPhase(TurnPhase::Roll, $game->phase);
        }
    }

    /**
     * Apply breeding for every rolled farm animal, capped by the bank pool.
     *
     * @return array<string, int>
     */
    private function applyBreeding(GameState $state, int $seat, DieFace $green, DieFace $red): array
    {
        $rolledCounts = [];

        foreach ([$green, $red] as $face) {
            $animal = $face->toAnimal();

            if ($animal === null) {
                continue;
            }

            $rolledCounts[$animal->value] = ($rolledCounts[$animal->value] ?? 0) + 1;
        }

        $gains = [];

        foreach ($rolledCounts as $animalValue => $rolledCount) {
            $animal = Animal::from($animalValue);
            $gain = intdiv($state->herdCount($seat, $animal) + $rolledCount, 2);
            $moved = $state->transferFromBank($seat, $animal, $gain, allowPartial: true);

            if ($moved > 0) {
                $gains[$animal->value] = $moved;
            }
        }

        return $gains;
    }

    /**
     * Resolve fox and wolf attacks independently.
     *
     * @return array{0: array<string, int>, 1: array<string, int>}
     */
    private function applyPredators(GameState $state, int $seat, DieFace $green, DieFace $red): array
    {
        $losses = [];
        $dogsUsed = [];

        if ($red === DieFace::Fox) {
            $this->resolveFoxAttack($state, $seat, $losses, $dogsUsed);
        }

        if ($green === DieFace::Wolf) {
            $this->resolveWolfAttack($state, $seat, $losses, $dogsUsed);
        }

        return [$losses, $dogsUsed];
    }

    /**
     * Resolve a fox attack: small dog sacrifices itself, otherwise rabbits drop to at most 1.
     *
     * @param  array<string, int>  $losses
     * @param  array<string, int>  $dogsUsed
     */
    private function resolveFoxAttack(GameState $state, int $seat, array &$losses, array &$dogsUsed): void
    {
        if ($state->herdCount($seat, Animal::SmallDog) >= 1) {
            $state->transferToBank($seat, Animal::SmallDog, 1);
            $dogsUsed[Animal::SmallDog->value] = 1;

            return;
        }

        $rabbits = $state->herdCount($seat, Animal::Rabbit);
        $lost = max(0, $rabbits - 1);

        if ($lost > 0) {
            $state->transferToBank($seat, Animal::Rabbit, $lost);
            $losses[Animal::Rabbit->value] = $lost;
        }
    }

    /**
     * Resolve a wolf attack: big dog sacrifices itself, otherwise sheep/pig/cow are lost.
     *
     * @param  array<string, int>  $losses
     * @param  array<string, int>  $dogsUsed
     */
    private function resolveWolfAttack(GameState $state, int $seat, array &$losses, array &$dogsUsed): void
    {
        if ($state->herdCount($seat, Animal::BigDog) >= 1) {
            $state->transferToBank($seat, Animal::BigDog, 1);
            $dogsUsed[Animal::BigDog->value] = 1;

            return;
        }

        foreach (self::WOLF_VULNERABLE_ANIMALS as $animal) {
            $owned = $state->herdCount($seat, $animal);

            if ($owned > 0) {
                $state->transferToBank($seat, $animal, $owned);
                $losses[$animal->value] = $owned;
            }
        }
    }

    /**
     * Build a human-readable Polish summary of the roll outcome for the event log.
     *
     * @param  array<string, int>  $gains
     * @param  array<string, int>  $losses
     * @param  array<string, int>  $dogsUsed
     */
    private function buildSummary(
        int $turn,
        int $seat,
        DieFace $green,
        DieFace $red,
        array $gains,
        array $losses,
        array $dogsUsed,
    ): string {
        $parts = ["Tura {$turn} (Miejsce {$seat}): Rzut — {$green->label()} / {$red->label()}."];

        if ($gains !== []) {
            $gainList = $this->formatAnimalCounts($gains);
            $parts[] = "Przychówek: {$gainList}.";
        }

        if ($dogsUsed !== []) {
            $dogList = $this->formatAnimalCounts($dogsUsed);
            $parts[] = "Obrona psem (zużyto): {$dogList}.";
        }

        if ($losses !== []) {
            $lossList = $this->formatAnimalCounts($losses);
            $parts[] = "Straty: {$lossList}.";
        }

        if ($gains === [] && $dogsUsed === [] && $losses === []) {
            $parts[] = 'Brak zmian w stadzie.';
        }

        return implode(' ', $parts);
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

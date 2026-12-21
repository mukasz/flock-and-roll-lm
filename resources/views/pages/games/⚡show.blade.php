<?php

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Models\Game;
use App\Models\GamePlayer;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Plansza gry')] class extends Component {
    public Game $game;

    public GamePlayer $currentPlayer;

    private ?GameState $cachedGameState = null;

    /**
     * Authorize the authenticated participant and bind the game.
     */
    public function mount(Game $game): void
    {
        $player = $game->players()
            ->where('user_id', Auth::id())
            ->first();

        abort_unless($player instanceof GamePlayer, 403);

        $this->game = $game;
        $this->currentPlayer = $player;
    }

    /**
     * Determine whether the game can currently be abandoned.
     */
    public function canAbandon(): bool
    {
        return $this->game->status->isActive();
    }

    /**
     * Determine whether the authenticated participant can currently advance the turn.
     */
    public function canAct(): bool
    {
        return $this->game->status === GameStatus::InProgress
            && $this->currentPlayer->result === null
            && $this->game->current_seat === $this->currentPlayer->seat;
    }

    /**
     * Hydrate the current game state DTO for read-only display.
     */
    public function gameState(): GameState
    {
        return $this->cachedGameState ??= GameState::fromArray($this->game->state ?? []);
    }

    /**
     * Get the current player's count for the given animal.
     */
    public function playerHerdCount(Animal $animal): int
    {
        $state = $this->gameState();

        if (! $state->hasSeat($this->currentPlayer->seat)) {
            return 0;
        }

        return $state->herdCount($this->currentPlayer->seat, $animal);
    }

    /**
     * Get the remaining bank count for the given animal.
     */
    public function bankCount(Animal $animal): int
    {
        return $this->gameState()->bankCount($animal);
    }

    /**
     * Get the last recorded dice roll from the game state, if any.
     *
     * @return array{green: string, red: string, seat?: int, turn?: int}|null
     */
    public function lastRoll(): ?array
    {
        $lastRoll = $this->game->state['last_roll'] ?? null;

        if (! is_array($lastRoll) || ! isset($lastRoll['green'], $lastRoll['red'])) {
            return null;
        }

        $result = [
            'green' => is_string($lastRoll['green']) ? $lastRoll['green'] : '',
            'red' => is_string($lastRoll['red']) ? $lastRoll['red'] : '',
        ];

        if (isset($lastRoll['seat']) && is_int($lastRoll['seat'])) {
            $result['seat'] = $lastRoll['seat'];
        }

        if (isset($lastRoll['turn']) && is_int($lastRoll['turn'])) {
            $result['turn'] = $lastRoll['turn'];
        }

        return $result;
    }

    /**
     * Map a temporary roll symbol key to its Polish display label.
     */
    public function formatRollSymbol(string $symbol): string
    {
        return match ($symbol) {
            'sheep' => 'Owca',
            'pig' => 'Świnia',
            default => $symbol,
        };
    }
}; ?>

<section class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    @if (session('error'))
        <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/50 dark:text-red-300" data-test="game-error-alert">
            {{ session('error') }}
        </div>
    @endif

    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl">Partia {{ $game->code }}</flux:heading>
            <flux:subheading>{{ $game->mode->label() }}</flux:subheading>
        </div>

        <div class="flex items-center gap-3">
            <flux:badge size="sm">{{ $game->status->label() }}</flux:badge>

            @if ($this->canAbandon())
                <flux:modal.trigger name="abandon-game">
                    <flux:button variant="danger" size="sm" data-test="open-abandon-game-modal">
                        Opuść grę
                    </flux:button>
                </flux:modal.trigger>
            @endif
        </div>
    </div>

    <div class="grid gap-4 sm:grid-cols-3">
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-800">
            <flux:text class="text-xs uppercase text-zinc-500 dark:text-zinc-400">Tryb</flux:text>
            <flux:heading size="lg" class="mt-1">{{ $game->mode->label() }}</flux:heading>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-800">
            <flux:text class="text-xs uppercase text-zinc-500 dark:text-zinc-400">Tura</flux:text>
            <flux:heading size="lg" class="mt-1">{{ $game->turn_count }}</flux:heading>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-800">
            <flux:text class="text-xs uppercase text-zinc-500 dark:text-zinc-400">Faza</flux:text>
            <flux:heading size="lg" class="mt-1">{{ $game->phase->label() }}</flux:heading>
        </div>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-700 dark:bg-zinc-800" data-test="player-herd-panel">
            <flux:heading size="lg">Twoje stado</flux:heading>
            <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3">
                @foreach (Animal::cases() as $animal)
                    <div
                        class="rounded-lg border border-zinc-200 bg-zinc-50 p-3 dark:border-zinc-700 dark:bg-zinc-900/50"
                        data-test="player-herd-{{ $animal->value }}"
                    >
                        <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">{{ $animal->label() }}</flux:text>
                        <flux:heading size="lg" class="mt-1">{{ $this->playerHerdCount($animal) }}</flux:heading>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-700 dark:bg-zinc-800" data-test="bank-panel">
            <flux:heading size="lg">Bank</flux:heading>
            <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3">
                @foreach (Animal::cases() as $animal)
                    <div
                        class="rounded-lg border border-zinc-200 bg-zinc-50 p-3 dark:border-zinc-700 dark:bg-zinc-900/50"
                        data-test="bank-{{ $animal->value }}"
                    >
                        <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">{{ $animal->label() }}</flux:text>
                        <flux:heading size="lg" class="mt-1">{{ $this->bankCount($animal) }}</flux:heading>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    @if ($this->canAct())
        <div class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-700 dark:bg-zinc-800" data-test="turn-action-panel">
            @if ($game->phase === TurnPhase::Trade)
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <flux:heading size="lg">Faza wymiany</flux:heading>
                        <flux:subheading>Wymiany z bankiem nie są jeszcze dostępne. Zatwierdź fazę wymiany, aby przejść do rzutu kośćmi.</flux:subheading>
                    </div>

                    <form method="POST" action="{{ route('games.action', $game) }}">
                        @csrf
                        <flux:button variant="primary" type="submit" data-test="confirm-trade-button">
                            Zatwierdź wymianę
                        </flux:button>
                    </form>
                </div>
            @elseif ($game->phase === TurnPhase::Roll)
                <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <flux:heading size="lg">Faza rzutu</flux:heading>
                        <flux:subheading>Wykonaj rzut kośćmi, aby zakończyć bieżącą turę.</flux:subheading>
                    </div>

                    <form method="POST" action="{{ route('games.action', $game) }}">
                        @csrf
                        <flux:button variant="primary" type="submit" data-test="roll-dice-button">
                            Rzuć kośćmi
                        </flux:button>
                    </form>
                </div>
            @endif
        </div>
    @elseif ($game->status === GameStatus::InProgress)
        <div class="rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-sm text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800/60 dark:text-zinc-300" data-test="waiting-for-turn-panel">
            @if ($this->currentPlayer->result !== null)
                Zakończyłeś już udział w tej partii.
            @else
                Oczekiwanie na ruch gracza na miejscu {{ $game->current_seat }}.
            @endif
        </div>
    @endif

    @if ($lastRoll = $this->lastRoll())
        <div class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-700 dark:bg-zinc-800" data-test="last-roll-panel">
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <flux:heading size="lg">Ostatni rzut</flux:heading>
                @if (isset($lastRoll['turn'], $lastRoll['seat']))
                    <flux:text class="text-xs text-zinc-500 dark:text-zinc-400">
                        Tura {{ $lastRoll['turn'] }} · Miejsce {{ $lastRoll['seat'] }}
                    </flux:text>
                @endif
            </div>

            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-4 dark:border-emerald-800 dark:bg-emerald-950/40">
                    <flux:text class="text-xs uppercase text-emerald-700 dark:text-emerald-300">Kostka zielona</flux:text>
                    <flux:heading size="lg" class="mt-1">{{ $this->formatRollSymbol($lastRoll['green']) }}</flux:heading>
                </div>

                <div class="rounded-lg border border-red-200 bg-red-50 p-4 dark:border-red-800 dark:bg-red-950/40">
                    <flux:text class="text-xs uppercase text-red-700 dark:text-red-300">Kostka czerwona</flux:text>
                    <flux:heading size="lg" class="mt-1">{{ $this->formatRollSymbol($lastRoll['red']) }}</flux:heading>
                </div>
            </div>
        </div>
    @endif

    @if ($this->canAbandon())
        <flux:modal name="abandon-game" class="max-w-md">
            <form method="POST" action="{{ route('games.abandon', $game) }}" class="space-y-6">
                @csrf

                <div>
                    <flux:heading size="lg">Opuść grę</flux:heading>
                    <flux:subheading>
                        Czy na pewno chcesz opuścić tę partię? Gra zostanie zakończona jako porzucona, a Twój wynik zostanie zapisany jako przegrana.
                    </flux:subheading>
                </div>

                <div class="flex justify-end gap-3">
                    <flux:modal.close>
                        <flux:button variant="ghost" type="button">Anuluj</flux:button>
                    </flux:modal.close>

                    <flux:button variant="danger" type="submit" data-test="confirm-abandon-game-button">
                        Opuść grę
                    </flux:button>
                </div>
            </form>
        </flux:modal>
    @endif
</section>

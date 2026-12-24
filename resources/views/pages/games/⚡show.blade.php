<?php

use App\Domain\Game\Actions\AbandonGameAction;
use App\Domain\Game\Actions\AdvancePhaseAction;
use App\Domain\Game\Actions\RunBotTurnAction;
use App\Domain\Game\Actions\StartGameAction;
use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\DieFace;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Exceptions\CannotAbandonGameException;
use App\Domain\Game\Exceptions\CannotAdvancePhaseException;
use App\Domain\Game\Exceptions\InsufficientAnimalsException;
use App\Domain\Game\Exceptions\InvalidTradeException;
use App\Domain\Game\Services\TradeService;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Plansza gry')] class extends Component {
    public Game $game;

    public GamePlayer $currentPlayer;

    public ?string $actionError = null;

    private ?GameState $cachedGameState = null;

    /**
     * Authorize the authenticated participant and bind the game.
     */
    public function mount(Game $game, RunBotTurnAction $botTurnAction): void
    {
        $player = $game->players()
            ->where('user_id', Auth::id())
            ->first();

        abort_unless($player instanceof GamePlayer, 403);

        $this->game = $game;
        $this->currentPlayer = $player;

        if (
            $this->game->mode === GameMode::Ai
            && $this->game->status === GameStatus::InProgress
            && $this->game->current_seat !== $this->currentPlayer->seat
        ) {
            $this->runBotTurnIfNeeded($this->authenticatedUser(), $botTurnAction);
        }
    }

    /**
     * Determine whether the game can currently be abandoned by the authenticated participant.
     */
    public function canAbandon(): bool
    {
        return $this->game->status->isActive()
            && $this->currentPlayer->result === null;
    }

    /**
     * Get the confirmation message displayed in the abandon game modal.
     */
    public function abandonModalMessage(): string
    {
        if ($this->game->mode === GameMode::Pvp && $this->game->status === GameStatus::InProgress) {
            return 'Czy na pewno chcesz opuścić tę partię? Wszystkie Twoje zwierzęta wrócą do banku, a pozostali gracze będą kontynuować rozgrywkę.';
        }

        return 'Czy na pewno chcesz opuścić tę partię? Gra zostanie zakończona jako porzucona, a Twój wynik zostanie zapisany jako przegrana.';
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
     * Determine whether the authenticated participant is the room host (seat 1).
     */
    public function isHost(): bool
    {
        return $this->currentPlayer->seat === 1;
    }

    /**
     * Build the shareable invite URL for joining the PvP waiting room.
     */
    public function inviteUrl(): string
    {
        return route('games.join', ['code' => $this->game->code]);
    }

    /**
     * Get players currently seated in the room ordered by seat number.
     *
     * @return Collection<int, GamePlayer>
     */
    public function waitingPlayers(): Collection
    {
        return $this->game->players()
            ->with('user')
            ->whereNull('result')
            ->orderBy('seat')
            ->get();
    }

    /**
     * Get all players belonging to this game ordered by seat number.
     *
     * @return Collection<int, GamePlayer>
     */
    public function tablePlayers(): Collection
    {
        return $this->game->players()
            ->with('user')
            ->orderBy('seat')
            ->get();
    }

    /**
     * Filter the table players collection to exclude the authenticated player.
     *
     * @param  Collection<int, GamePlayer>  $players
     * @return Collection<int, GamePlayer>
     */
    public function opponents(Collection $players): Collection
    {
        return $players
            ->filter(fn (GamePlayer $player): bool => $player->id !== $this->currentPlayer->id)
            ->values();
    }

    /**
     * Resolve the player record for the seat whose turn is currently active.
     *
     * @param  Collection<int, GamePlayer>  $players
     */
    public function activeTurnPlayer(Collection $players): ?GamePlayer
    {
        return $players->first(
            fn (GamePlayer $player): bool => $player->seat === $this->game->current_seat
        );
    }

    /**
     * Determine whether an opponent left the game while it is still in progress.
     */
    public function hasOpponentLeft(GamePlayer $opponent): bool
    {
        return $this->game->status === GameStatus::InProgress
            && $opponent->result !== null;
    }

    /**
     * Determine whether it is currently the given opponent's turn.
     */
    public function isOpponentTurn(GamePlayer $opponent): bool
    {
        return $this->game->status === GameStatus::InProgress
            && $opponent->result === null
            && $this->game->current_seat === $opponent->seat;
    }

    /**
     * Get a display name for the given player record.
     */
    public function playerDisplayName(GamePlayer $player): string
    {
        if ($player->is_ai) {
            return "Bot {$player->seat}";
        }

        return $player->user?->name ?? "Miejsce {$player->seat}";
    }

    /**
     * Get the animal count for the given seat, or 0 if the seat is absent from state.
     */
    public function seatHerdCount(int $seat, Animal $animal): int
    {
        $state = $this->gameState();

        if (! $state->hasSeat($seat)) {
            return 0;
        }

        return $state->herdCount($seat, $animal);
    }

    /**
     * Get how many of the 5 victory farm species the given seat owns.
     */
    public function seatFarmProgress(int $seat): int
    {
        $state = $this->gameState();

        if (! $state->hasSeat($seat)) {
            return 0;
        }

        return $state->farmSpeciesCount($seat);
    }

    /**
     * Determine whether the authenticated host can start the waiting PvP room.
     */
    public function canStartGame(int $playerCount): bool
    {
        return $this->isHost()
            && $this->game->mode === GameMode::Pvp
            && $this->game->status === GameStatus::Waiting
            && $playerCount >= StartGameAction::MIN_PLAYERS
            && $playerCount <= StartGameAction::MAX_PLAYERS;
    }

    /**
     * Determine whether the component should poll for updates.
     *
     * Polling runs in the PvP waiting room and while waiting for another player's turn,
     * and stops during the logged-in player's own turn so trade composition is not interrupted.
     */
    public function shouldPoll(): bool
    {
        if ($this->game->mode !== GameMode::Pvp || ! $this->game->status->isActive()) {
            return false;
        }

        return $this->game->status === GameStatus::Waiting
            || $this->game->current_seat !== $this->currentPlayer->seat;
    }

    /**
     * Determine whether this game has finished in a supported mode (Single, AI, or PvP).
     */
    public function hasGameFinished(): bool
    {
        return in_array($this->game->mode, [GameMode::Single, GameMode::Ai, GameMode::Pvp], true)
            && $this->game->status === GameStatus::Finished;
    }

    /**
     * Determine whether the authenticated player won this game.
     */
    public function hasCurrentPlayerWon(): bool
    {
        return $this->currentPlayer->result === GameResult::Win;
    }

    /**
     * Resolve the winning player record for a finished game, if available.
     *
     * @param  Collection<int, GamePlayer>  $players
     */
    public function winnerPlayer(Collection $players): ?GamePlayer
    {
        return $players->first(
            fn (GamePlayer $player): bool => $player->result === GameResult::Win
        );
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
        return $this->seatHerdCount($this->currentPlayer->seat, $animal);
    }

    /**
     * Get the remaining bank count for the given animal.
     */
    public function bankCount(Animal $animal): int
    {
        return $this->gameState()->bankCount($animal);
    }

    /**
     * Get quick trade offers currently affordable for the player and available in the bank.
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
    public function availableQuickTrades(): array
    {
        return app(TradeService::class)->availableQuickTrades(
            $this->gameState(),
            $this->currentPlayer->seat,
        );
    }

    /**
     * Get the animals currently owned by the player (count >= 1).
     *
     * @return list<Animal>
     */
    public function ownedAnimals(): array
    {
        return array_values(array_filter(
            Animal::cases(),
            fn (Animal $animal): bool => $this->playerHerdCount($animal) >= 1,
        ));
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
     * Get the one-line Polish summary from the latest roll entry in the game log.
     */
    public function lastRollSummary(): ?string
    {
        $log = $this->gameState()->log();

        for ($index = count($log) - 1; $index >= 0; $index--) {
            $entry = $log[$index];

            if (($entry['type'] ?? null) !== 'roll') {
                continue;
            }

            $summary = $entry['summary'] ?? null;

            return is_string($summary) && $summary !== '' ? $summary : null;
        }

        return null;
    }

    /**
     * Map a roll symbol key to its Polish display label.
     */
    public function formatRollSymbol(string $symbol): string
    {
        return DieFace::tryFrom($symbol)?->label() ?? $symbol;
    }

    /**
     * Execute one of the canonical quick trades without full-page reload.
     */
    public function quickTrade(string $offerId, AdvancePhaseAction $action, TradeService $tradeService): void
    {
        $this->actionError = null;
        $user = $this->authenticatedUser();

        $offers = $tradeService->availableQuickTrades(
            $this->gameState(),
            $this->currentPlayer->seat,
        );

        $selected = null;

        foreach ($offers as $offer) {
            if ($offer['id'] === $offerId) {
                $selected = $offer;
                break;
            }
        }

        if ($selected === null) {
            $this->actionError = 'Ta szybka wymiana nie jest już dostępna.';

            return;
        }

        $this->executeAdvancePhase($action, $user, [
            'give' => $selected['give'],
            'receive' => $selected['receive'],
        ]);
    }

    /**
     * Execute a custom bank trade submitted from the Alpine.js builder.
     *
     * @param  array<mixed, mixed>  $give
     * @param  array<mixed, mixed>  $receive
     */
    public function submitTrade(array $give, array $receive, AdvancePhaseAction $action): void
    {
        $this->actionError = null;
        $user = $this->authenticatedUser();

        $this->executeAdvancePhase($action, $user, [
            'give' => $this->normalizeTradeInput($give),
            'receive' => $this->normalizeTradeInput($receive),
        ]);
    }

    /**
     * Skip the current trade phase without exchanging animals.
     */
    public function skipTrade(AdvancePhaseAction $action): void
    {
        $this->actionError = null;
        $user = $this->authenticatedUser();

        $this->executeAdvancePhase($action, $user, ['skip' => true]);
    }

    /**
     * Execute the dice roll phase for the active player.
     */
    public function roll(AdvancePhaseAction $action, RunBotTurnAction $botTurnAction): void
    {
        $this->actionError = null;
        $user = $this->authenticatedUser();

        $this->executeAdvancePhase($action, $user);

        if ($this->actionError === null) {
            $this->runBotTurnIfNeeded($user, $botTurnAction);
        }
    }

    /**
     * Abandon the active game and redirect back to the lobby.
     */
    public function abandon(AbandonGameAction $action): mixed
    {
        $this->actionError = null;
        $user = $this->authenticatedUser();

        try {
            $action->execute($this->game, $user);
        } catch (CannotAbandonGameException $exception) {
            $this->actionError = $exception->getMessage();
            $this->refreshGameState();

            return null;
        }

        session()->flash('status', 'Gra została opuszczona.');

        return $this->redirectRoute('lobby', navigate: true);
    }

    /**
     * Run AdvancePhaseAction and capture domain errors cleanly for Livewire UI.
     *
     * @param  array<string, mixed>  $payload
     */
    private function executeAdvancePhase(AdvancePhaseAction $action, User $user, array $payload = []): void
    {
        try {
            $action->execute($this->game, $user, $payload);
        } catch (CannotAdvancePhaseException|InvalidTradeException|InsufficientAnimalsException $exception) {
            $this->actionError = $exception->getMessage();
        }

        $this->refreshGameState();
    }

    /**
     * Trigger the synchronous bot turn when an AI game is still in progress.
     */
    private function runBotTurnIfNeeded(User $user, RunBotTurnAction $botTurnAction): void
    {
        if ($this->game->mode !== GameMode::Ai || $this->game->status !== GameStatus::InProgress) {
            return;
        }

        $botTurnAction->execute($this->game, $user);
        $this->refreshGameState();
    }

    /**
     * Reload persisted game and participant models and clear cached DTO.
     */
    private function refreshGameState(): void
    {
        $this->game->refresh();
        $this->currentPlayer->refresh();
        $this->cachedGameState = null;
    }

    /**
     * Return the authenticated User instance or abort with 403.
     */
    private function authenticatedUser(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * Cast incoming trade quantities to positive integers keyed by animal value.
     *
     * @param  array<mixed, mixed>  $items
     * @return array<string, int>
     */
    private function normalizeTradeInput(array $items): array
    {
        $normalized = [];

        foreach ($items as $animalKey => $quantity) {
            if (! is_string($animalKey)) {
                continue;
            }

            if (is_int($quantity) || (is_string($quantity) && ctype_digit($quantity))) {
                $intQuantity = (int) $quantity;

                if ($intQuantity > 0) {
                    $normalized[$animalKey] = $intQuantity;
                }
            }
        }

        return $normalized;
    }

    /**
     * Build JSON-serializable animal metadata for Alpine.js live balance calculation.
     *
     * @return array<string, int>
     */
    public function animalRabbitValues(): array
    {
        $values = [];

        foreach (Animal::cases() as $animal) {
            $values[$animal->value] = $animal->rabbitValue();
        }

        return $values;
    }

    /**
     * Build JSON-serializable Polish animal labels for Alpine.js trade summary.
     *
     * @return array<string, string>
     */
    public function animalLabels(): array
    {
        $labels = [];

        foreach (Animal::cases() as $animal) {
            $labels[$animal->value] = $animal->label();
        }

        return $labels;
    }

    /**
     * Build initial zeroed quantities map for Alpine.js trade builder.
     *
     * @return array<string, int>
     */
    public function emptyTradeMap(): array
    {
        $map = [];

        foreach (Animal::cases() as $animal) {
            $map[$animal->value] = 0;
        }

        return $map;
    }

    /**
     * Build player's herd limits for Alpine.js +/- upper bounds.
     *
     * @return array<string, int>
     */
    public function herdCountsMap(): array
    {
        $counts = [];

        foreach (Animal::cases() as $animal) {
            $counts[$animal->value] = $this->playerHerdCount($animal);
        }

        return $counts;
    }

    /**
     * Build bank limits for Alpine.js +/- upper bounds.
     *
     * @return array<string, int>
     */
    public function bankCountsMap(): array
    {
        $counts = [];

        foreach (Animal::cases() as $animal) {
            $counts[$animal->value] = $this->bankCount($animal);
        }

        return $counts;
    }

    /**
     * Build single-step downgrade rules for farm animals for Alpine.js trade validation.
     *
     * @return array<string, array{animal: string, count: int}>
     */
    public function animalDowngradeRules(): array
    {
        $rules = [];

        foreach (Animal::cases() as $animal) {
            $target = $animal->downgradeTarget();

            if ($target !== null) {
                $rules[$animal->value] = [
                    'animal' => $target['animal']->value,
                    'count' => $target['count'],
                ];
            }
        }

        return $rules;
    }

    /**
     * Build guard dog animal keys excluded from the single-step downgrade rule.
     *
     * @return list<string>
     */
    public function guardDogValues(): array
    {
        return array_map(
            fn (Animal $dog): string => $dog->value,
            Animal::guardDogs(),
        );
    }
}; ?>

@php
    $isWaiting = $game->status === GameStatus::Waiting;
    $waitingPlayers = $isWaiting ? $this->waitingPlayers() : collect();
    $isPvpBoard = ! $isWaiting && $game->mode !== GameMode::Single;
    $tablePlayers = $isPvpBoard ? $this->tablePlayers() : collect();
    $opponents = $isPvpBoard ? $this->opponents($tablePlayers) : collect();
    $activeTurnPlayer = $isPvpBoard ? $this->activeTurnPlayer($tablePlayers) : null;
    $activeTurnPlayerName = $activeTurnPlayer ? $this->playerDisplayName($activeTurnPlayer) : "Miejsce {$game->current_seat}";
    $inviteUrl = $isWaiting ? $this->inviteUrl() : '';
    $quickTrades = ! $isWaiting && $this->canAct() && $game->phase === TurnPhase::Trade ? $this->availableQuickTrades() : [];
    $ownedAnimals = $isWaiting ? [] : $this->ownedAnimals();
    $lastRoll = $isWaiting ? null : $this->lastRoll();
    $lastRollSummary = $lastRoll ? $this->lastRollSummary() : null;
    $herdLimits = $isWaiting ? [] : $this->herdCountsMap();
    $bankLimits = $isWaiting ? [] : $this->bankCountsMap();
    $tradeBuilderKey = 'trade-builder-'.$game->turn_count.'-'.$game->current_seat.'-'.md5((string) json_encode([$herdLimits, $bankLimits]));
    $showEndGameModal = $this->hasGameFinished();
    $hasWon = $showEndGameModal && $this->hasCurrentPlayerWon();
    $winnerPlayer = $showEndGameModal && ! $hasWon && $isPvpBoard ? $this->winnerPlayer($tablePlayers) : null;
    $winnerName = $winnerPlayer ? $this->playerDisplayName($winnerPlayer) : null;
@endphp

<section
    class="mx-auto flex min-h-[calc(100dvh-4.5rem)] w-full max-w-4xl flex-col gap-3 pb-24 sm:gap-4 sm:pb-6"
    @if ($this->shouldPoll()) wire:poll.2s.visible @endif
>
    {{-- Alerts --}}
    @if ($actionError)
        <div
            class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/50 dark:text-red-300"
            role="alert"
            data-test="game-error-alert"
        >
            {{ $actionError }}
        </div>
    @elseif (session('error'))
        <div
            class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/50 dark:text-red-300"
            role="alert"
            data-test="game-error-alert"
        >
            {{ session('error') }}
        </div>
    @endif

    @if ($errors->any())
        <div
            class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/50 dark:text-red-300"
            data-test="game-validation-alert"
        >
            <ul class="list-disc space-y-1 pl-5">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Compact status bar --}}
    <header class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-zinc-200 bg-white px-3 py-2.5 shadow-xs dark:border-zinc-700 dark:bg-zinc-900/70 sm:px-4">
        <div class="flex min-w-0 flex-wrap items-center gap-2">
            <span class="font-mono text-sm font-semibold tracking-wide text-zinc-900 dark:text-zinc-100" data-test="game-code">
                {{ $game->code }}
            </span>

            @if (! $isWaiting)
                <span class="rounded-md bg-zinc-100 px-2 py-0.5 text-xs font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                    Tura {{ $game->turn_count }}
                </span>
            @endif

            @if ($game->status === GameStatus::InProgress)
                <flux:badge size="sm" :color="$game->phase === TurnPhase::Trade ? 'amber' : 'emerald'" data-test="game-phase-badge">
                    {{ $game->phase->label() }}
                </flux:badge>
            @else
                <flux:badge size="sm" data-test="game-status-badge">
                    {{ $game->status->label() }}
                </flux:badge>
            @endif
        </div>

        <div class="flex items-center gap-1.5">
            @if (! $isWaiting)
                <flux:modal.trigger name="bank-panel">
                    <flux:button
                        type="button"
                        variant="outline"
                        size="sm"
                        icon="building-library"
                        data-test="toggle-bank-button"
                    >
                        Bank
                    </flux:button>
                </flux:modal.trigger>
            @endif

            @if ($this->canAbandon())
                <flux:modal.trigger name="abandon-game">
                    <flux:button
                        type="button"
                        variant="ghost"
                        size="sm"
                        icon="arrow-right-start-on-rectangle"
                        class="text-red-600 hover:bg-red-50 hover:text-red-700 dark:text-red-400 dark:hover:bg-red-950/50 dark:hover:text-red-300"
                        aria-label="Opuść grę"
                        data-test="open-abandon-game-modal"
                    >
                        <span class="hidden sm:inline">Opuść grę</span>
                    </flux:button>
                </flux:modal.trigger>
            @endif
        </div>
    </header>

    @if ($isWaiting)
        {{-- Waiting room panel --}}
        <div
            class="space-y-6 rounded-xl border border-zinc-200 bg-white p-5 shadow-xs dark:border-zinc-700 dark:bg-zinc-900/60 sm:p-6"
            data-test="waiting-room-panel"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <flux:heading size="lg">Poczekalnia</flux:heading>
                    <flux:subheading>
                        Udostępnij link zaproszenia znajomym. Gra obsługuje od 2 do 5 graczy.
                    </flux:subheading>
                </div>

                <flux:badge size="sm" data-test="waiting-players-count">
                    {{ $waitingPlayers->count() }} / 5 graczy
                </flux:badge>
            </div>

            {{-- Invite link --}}
            <div
                class="space-y-2 rounded-xl border border-zinc-200 bg-zinc-50 p-4 dark:border-zinc-700 dark:bg-zinc-800/60"
                x-data="{
                    inviteUrl: @js($inviteUrl),
                    copied: false,
                    copiedTimer: null,
                    copyLink() {
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(this.inviteUrl).then(() => {
                                this.markCopied();
                            }).catch(() => {
                                this.fallbackCopy();
                            });
                            return;
                        }
                        this.fallbackCopy();
                    },
                    fallbackCopy() {
                        const input = this.$refs.inviteInput;
                        if (!input) return;
                        input.focus();
                        input.select();
                        try {
                            if (document.execCommand('copy')) {
                                this.markCopied();
                            }
                        } catch {
                            // Clipboard copy unavailable; leave link selected for manual copying.
                        }
                    },
                    markCopied() {
                        if (this.copiedTimer) {
                            clearTimeout(this.copiedTimer);
                        }
                        this.copied = true;
                        this.copiedTimer = setTimeout(() => {
                            this.copied = false;
                            this.copiedTimer = null;
                        }, 2000);
                    }
                }"
            >
                <label for="invite-link-input" class="block text-xs font-semibold tracking-wider text-zinc-500 uppercase dark:text-zinc-400">
                    Link zaproszenia
                </label>

                <div class="flex flex-col gap-2 sm:flex-row">
                    <input
                        id="invite-link-input"
                        x-ref="inviteInput"
                        type="text"
                        readonly
                        value="{{ $inviteUrl }}"
                        data-test="invite-link-input"
                        class="w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 font-mono text-sm text-zinc-800 focus:outline-none dark:border-zinc-600 dark:bg-zinc-900 dark:text-zinc-100"
                    />

                    <flux:button
                        type="button"
                        variant="outline"
                        icon="clipboard-document"
                        x-on:click="copyLink()"
                        data-test="copy-invite-link-button"
                        class="shrink-0"
                    >
                        <span x-show="!copied">Kopiuj link</span>
                        <span x-show="copied" x-cloak>Skopiowano!</span>
                    </flux:button>
                </div>
            </div>

            {{-- Seated players list --}}
            <div class="space-y-3">
                <span class="block text-xs font-semibold tracking-wider text-zinc-500 uppercase dark:text-zinc-400">
                    Gracze przy stole
                </span>

                <ul class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 bg-white dark:divide-zinc-700 dark:border-zinc-700 dark:bg-zinc-900/40" data-test="waiting-players-list">
                    @foreach ($waitingPlayers as $waitingPlayer)
                        <li
                            wire:key="waiting-player-{{ $waitingPlayer->id }}"
                            data-test="waiting-player-seat-{{ $waitingPlayer->seat }}"
                            class="flex items-center justify-between gap-3 px-4 py-3"
                        >
                            <div class="flex min-w-0 items-center gap-3">
                                <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-zinc-100 text-xs font-semibold text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">
                                    {{ $waitingPlayer->seat }}
                                </span>
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-medium text-zinc-900 dark:text-zinc-100">
                                        {{ $waitingPlayer->user?->name ?? 'Gracz' }}
                                    </p>
                                    <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                        Miejsce {{ $waitingPlayer->seat }}
                                    </p>
                                </div>
                            </div>

                            @if ($waitingPlayer->seat === 1)
                                <flux:badge size="sm" color="amber">Host</flux:badge>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>

            {{-- Host start control --}}
            @if ($this->isHost())
                @php
                    $canStartGame = $this->canStartGame($waitingPlayers->count());
                @endphp
                <div class="flex flex-col gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700 sm:flex-row sm:items-center sm:justify-between">
                    @if ($canStartGame)
                        <p class="text-xs text-emerald-700 dark:text-emerald-400" data-test="ready-to-start-hint">
                            Wszystko gotowe — możesz rozpocząć grę.
                        </p>
                    @else
                        <p class="text-xs text-zinc-500 dark:text-zinc-400" data-test="min-players-hint">
                            Potrzeba co najmniej 2 graczy, aby rozpocząć grę.
                        </p>
                    @endif

                    <form method="POST" action="{{ route('games.start', $game) }}">
                        @csrf
                        <flux:button
                            type="submit"
                            variant="primary"
                            :disabled="! $canStartGame"
                            data-test="start-pvp-game-button"
                        >
                            Rozpocznij grę
                        </flux:button>
                    </form>
                </div>
            @else
                <div class="border-t border-zinc-200 pt-4 dark:border-zinc-700">
                    <p class="text-xs text-zinc-500 dark:text-zinc-400" data-test="waiting-for-host-hint">
                        Oczekiwanie na rozpoczęcie gry przez hosta.
                    </p>
                </div>
            @endif
        </div>
    @else
    {{-- Opponents bar (hidden in single-player mode) --}}
    @if ($isPvpBoard && $opponents->isNotEmpty())
        <div
            class="flex gap-2 overflow-x-auto pb-1 snap-x snap-mandatory sm:grid sm:grid-cols-2 sm:overflow-visible sm:pb-0 md:grid-cols-4"
            data-test="opponent-panel"
        >
            @foreach ($opponents as $opponent)
                @php
                    $opponentProgress = $this->seatFarmProgress($opponent->seat);
                    $opponentLeft = $this->hasOpponentLeft($opponent);
                    $opponentTurn = $this->isOpponentTurn($opponent);
                    $opponentName = $this->playerDisplayName($opponent);
                    $opponentCardClasses = match (true) {
                        $opponentLeft => 'border-zinc-200 bg-zinc-100/80 text-zinc-500 opacity-65 dark:border-zinc-700 dark:bg-zinc-900/50 dark:text-zinc-400',
                        $opponentTurn => 'border-emerald-400 bg-emerald-50/70 text-zinc-900 ring-1 ring-emerald-300 dark:border-emerald-600 dark:bg-emerald-950/30 dark:text-zinc-100 dark:ring-emerald-700',
                        default => 'border-zinc-200 bg-white text-zinc-900 hover:border-zinc-300 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900/60 dark:text-zinc-100 dark:hover:border-zinc-600 dark:hover:bg-zinc-800/60',
                    };
                @endphp
                <flux:modal.trigger name="opponent-herd-{{ $opponent->seat }}" wire:key="opponent-card-trigger-{{ $opponent->seat }}">
                    <button
                        type="button"
                        wire:key="opponent-card-{{ $opponent->seat }}"
                        data-test="opponent-card-{{ $opponent->seat }}"
                        class="flex min-w-[9.5rem] shrink-0 snap-start flex-col justify-between gap-1.5 rounded-xl border px-3 py-2 text-left shadow-xs transition sm:min-w-0 {{ $opponentCardClasses }}"
                    >
                        <div class="flex items-center justify-between gap-1.5">
                            <span class="truncate text-xs font-semibold" title="{{ $opponentName }}">
                                {{ $opponentName }}
                            </span>

                            @if ($opponentLeft)
                                <flux:badge size="sm" color="zinc" data-test="opponent-left-badge-{{ $opponent->seat }}">
                                    Opuścił
                                </flux:badge>
                            @elseif ($opponentTurn)
                                <flux:badge size="sm" color="emerald" data-test="opponent-turn-badge-{{ $opponent->seat }}">
                                    Tura
                                </flux:badge>
                            @endif
                        </div>

                        <div class="flex items-center justify-between gap-2 text-xs">
                            <span
                                class="font-semibold tabular-nums {{ $opponentLeft ? 'text-zinc-500 dark:text-zinc-400' : 'text-zinc-700 dark:text-zinc-200' }}"
                                data-test="opponent-progress-{{ $opponent->seat }}"
                            >
                                {{ $opponentProgress }}/5
                            </span>

                            <div class="flex items-center gap-1">
                                @foreach (Animal::guardDogs() as $dog)
                                    @php
                                        $dogCount = $this->seatHerdCount($opponent->seat, $dog);
                                    @endphp
                                    @if ($dogCount >= 1)
                                        <span
                                            class="inline-flex items-center gap-0.5 rounded-md bg-amber-100/90 px-1 py-0.5 text-amber-800 dark:bg-amber-950/60 dark:text-amber-200"
                                            title="{{ $dog->label() }}: {{ $dogCount }}"
                                            data-test="opponent-dog-{{ $opponent->seat }}-{{ $dog->value }}"
                                        >
                                            <x-animal-icon :name="$dog->value" class="size-3.5" />
                                            @if ($dogCount > 1)
                                                <span class="text-[10px] font-bold leading-none tabular-nums">{{ $dogCount }}</span>
                                            @endif
                                        </span>
                                    @endif
                                @endforeach
                            </div>
                        </div>
                    </button>
                </flux:modal.trigger>
            @endforeach
        </div>
    @endif

    {{-- Player herd panel --}}
    <div
        class="rounded-xl border border-zinc-200 bg-white p-3 shadow-xs dark:border-zinc-700 dark:bg-zinc-900/60 sm:p-4"
        data-test="player-herd-panel"
    >
        <div class="flex items-center justify-between">
            <flux:heading size="sm">Twoje stado</flux:heading>
            <span class="text-xs text-zinc-500 dark:text-zinc-400">
                {{ $game->mode->label() }}
            </span>
        </div>

        {{-- Farming row (5 species to win) --}}
        <div class="mt-2.5">
            <div class="mb-1.5 flex items-center justify-between">
                <span class="text-[11px] font-semibold tracking-wider text-zinc-500 uppercase dark:text-zinc-400">
                    Hodowla (cel: po 1 szt.)
                </span>
            </div>

            <div class="grid grid-cols-5 gap-1.5 sm:gap-2.5">
                @foreach (Animal::farmAnimals() as $animal)
                    @php
                        $count = $this->playerHerdCount($animal);
                        $hasAny = $count >= 1;
                    @endphp
                    <div
                        wire:key="herd-{{ $animal->value }}"
                        data-test="player-herd-{{ $animal->value }}"
                        class="flex flex-col items-center justify-center rounded-xl border px-1 py-2 text-center transition sm:px-2 sm:py-3 {{ $hasAny ? 'border-emerald-300 bg-emerald-50/80 text-emerald-900 shadow-xs dark:border-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-100' : 'border-zinc-200 bg-zinc-50 text-zinc-400 dark:border-zinc-700/80 dark:bg-zinc-900/40 dark:text-zinc-500' }}"
                    >
                        <x-animal-icon :name="$animal->value" class="size-6 sm:size-7" />
                        <span class="mt-1 truncate text-[10px] font-medium leading-tight sm:text-xs">
                            {{ $animal->label() }}
                        </span>
                        <span class="mt-0.5 text-base font-bold leading-none tabular-nums sm:text-xl">
                            {{ $count }}
                        </span>
                    </div>
                @endforeach
            </div>
        </div>

        {{-- Guard dogs row (2 species protecting against predators) --}}
        <div class="mt-3 border-t border-zinc-200/80 pt-2.5 dark:border-zinc-700/70">
            <span class="mb-1.5 block text-[11px] font-semibold tracking-wider text-zinc-500 uppercase dark:text-zinc-400">
                Ochrona
            </span>

            <div class="grid grid-cols-2 gap-2">
                @foreach (Animal::guardDogs() as $dog)
                    @php
                        $count = $this->playerHerdCount($dog);
                        $hasAny = $count >= 1;
                        $protectsAgainst = $dog === Animal::SmallDog ? 'Lis' : 'Wilk';
                    @endphp
                    <div
                        wire:key="herd-{{ $dog->value }}"
                        data-test="player-herd-{{ $dog->value }}"
                        class="flex items-center justify-between gap-2 rounded-xl border px-3 py-2 transition {{ $hasAny ? 'border-amber-300 bg-amber-50/80 text-amber-900 shadow-xs dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100' : 'border-zinc-200 bg-zinc-50 text-zinc-400 dark:border-zinc-700/80 dark:bg-zinc-900/40 dark:text-zinc-500' }}"
                    >
                        <div class="flex min-w-0 items-center gap-2">
                            <x-animal-icon :name="$dog->value" class="size-6 shrink-0" />
                            <div class="min-w-0">
                                <div class="truncate text-xs font-semibold leading-tight">{{ $dog->label() }}</div>
                                <div class="text-[11px] opacity-80">vs {{ $protectsAgainst }}</div>
                            </div>
                        </div>
                        <span class="text-lg font-bold tabular-nums">{{ $count }}</span>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    {{-- Spacer pushes last roll & action zone closer to thumb on tall mobile screens --}}
    <div class="hidden flex-1 sm:block"></div>

    {{-- Last roll bar (always above actions, visible also in trade phase) --}}
    @if ($lastRoll)
        <div
            class="rounded-xl border border-zinc-200 bg-white px-3 py-2.5 shadow-xs dark:border-zinc-700 dark:bg-zinc-900/60 sm:px-4"
            data-test="last-roll-panel"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex items-center gap-2">
                    <span class="text-xs font-semibold tracking-wider text-zinc-500 uppercase dark:text-zinc-400">
                        Ostatni rzut
                    </span>
                    @if (isset($lastRoll['turn'], $lastRoll['seat']))
                        <span class="text-xs text-zinc-500 dark:text-zinc-400">
                            Tura {{ $lastRoll['turn'] }} · Miejsce {{ $lastRoll['seat'] }}
                        </span>
                    @endif
                </div>

                <div class="flex items-center gap-2">
                    <div
                        wire:key="die-green"
                        class="flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-2 py-1 text-xs font-semibold text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-200"
                    >
                        <x-animal-icon :name="$lastRoll['green']" class="size-4" />
                        <span>{{ $this->formatRollSymbol($lastRoll['green']) }}</span>
                    </div>

                    <div
                        wire:key="die-red"
                        class="flex items-center gap-1.5 rounded-lg border border-red-200 bg-red-50 px-2 py-1 text-xs font-semibold text-red-800 dark:border-red-800 dark:bg-red-950/50 dark:text-red-200"
                    >
                        <x-animal-icon :name="$lastRoll['red']" class="size-4" />
                        <span>{{ $this->formatRollSymbol($lastRoll['red']) }}</span>
                    </div>
                </div>
            </div>

            @if ($lastRollSummary)
                <p class="mt-1.5 truncate text-xs text-zinc-600 dark:text-zinc-300" title="{{ $lastRollSummary }}">
                    {{ $lastRollSummary }}
                </p>
            @endif
        </div>
    @endif

    {{-- Turn banner above action zone (PvP) --}}
    @if ($isPvpBoard && $game->status === GameStatus::InProgress)
        @if ($this->canAct())
            <div
                class="flex items-center justify-between gap-2 rounded-xl border border-emerald-300 bg-emerald-50/90 px-3 py-2 text-sm font-semibold text-emerald-900 dark:border-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-100 sm:px-4"
                data-test="turn-banner"
            >
                <span>Twoja tura</span>
                <span class="text-xs font-medium text-emerald-700 dark:text-emerald-300">{{ $game->phase->label() }}</span>
            </div>
        @else
            <div
                class="flex items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2 text-sm font-semibold text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-100 sm:px-4"
                data-test="turn-banner"
            >
                <span class="truncate">Tura gracza: {{ $activeTurnPlayerName }}</span>
                <span class="shrink-0 text-xs font-medium text-amber-700 dark:text-amber-300">{{ $game->phase->label() }}</span>
            </div>
        @endif
    @endif

    {{-- Turn action zone --}}
    @if ($this->canAct())
        @if ($game->phase === TurnPhase::Trade)
            <div
                class="space-y-3 rounded-xl border border-zinc-200 bg-white p-3 shadow-xs dark:border-zinc-700 dark:bg-zinc-900/60 sm:p-4"
                data-test="turn-action-panel"
            >
                <div class="flex items-center justify-between gap-2">
                    <flux:heading size="sm">Wymiana z bankiem</flux:heading>
                    <span class="text-xs text-zinc-500 dark:text-zinc-400">Opcjonalnie: 1 na turę</span>
                </div>

                @if ($quickTrades !== [])
                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2" data-test="quick-trades-list">
                        @foreach ($quickTrades as $offer)
                            <button
                                type="button"
                                wire:key="quick-trade-{{ $offer['id'] }}"
                                wire:click="quickTrade('{{ $offer['id'] }}')"
                                wire:loading.attr="disabled"
                                wire:target="quickTrade,skipTrade,submitTrade"
                                data-test="quick-trade-{{ $offer['id'] }}"
                                class="flex min-h-12 w-full items-center justify-between rounded-xl border border-zinc-200 bg-zinc-50 px-3 py-2 text-left text-sm font-medium text-zinc-900 transition hover:border-emerald-400 hover:bg-emerald-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-zinc-700 dark:bg-zinc-800/70 dark:text-zinc-100 dark:hover:border-emerald-600 dark:hover:bg-emerald-950/40"
                            >
                                <span class="flex items-center gap-1.5">
                                    <span class="font-bold tabular-nums">{{ $offer['give_count'] }}</span>
                                    <x-animal-icon :name="$offer['give_animal']->value" class="size-5 text-zinc-600 dark:text-zinc-300" />
                                    <span class="text-xs text-zinc-600 dark:text-zinc-300">{{ $offer['give_animal']->label() }}</span>
                                </span>
                                <span class="px-1 text-zinc-400">→</span>
                                <span class="flex items-center gap-1.5 text-emerald-700 dark:text-emerald-300">
                                    <span class="font-bold tabular-nums">{{ $offer['receive_count'] }}</span>
                                    <x-animal-icon :name="$offer['receive_animal']->value" class="size-5" />
                                    <span class="text-xs font-semibold">{{ $offer['receive_animal']->label() }}</span>
                                </span>
                            </button>
                        @endforeach
                    </div>
                @else
                    <div
                        class="flex flex-col gap-2 rounded-xl border border-zinc-200 bg-zinc-50 p-3 text-sm text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-zinc-300 sm:flex-row sm:items-center sm:justify-between"
                        data-test="no-quick-trades-notice"
                    >
                        <span>Brak szybkich wymian dla obecnego stada.</span>
                        <flux:button
                            type="button"
                            variant="primary"
                            size="sm"
                            wire:click="skipTrade"
                            wire:loading.attr="disabled"
                            data-test="skip-to-roll-button"
                        >
                            Przejdź do rzutu
                        </flux:button>
                    </div>
                @endif

                {{-- Collapsible custom trade builder (Alpine.js live balance) --}}
                <div
                    wire:key="{{ $tradeBuilderKey }}"
                    x-data="{
                        showCustomTrade: false,
                        give: @js($this->emptyTradeMap()),
                        receive: @js($this->emptyTradeMap()),
                        values: @js($this->animalRabbitValues()),
                        labels: @js($this->animalLabels()),
                        downgradeRules: @js($this->animalDowngradeRules()),
                        guardDogs: @js($this->guardDogValues()),
                        herdLimits: @js($herdLimits),
                        bankLimits: @js($bankLimits),
                        activeEntries(map) {
                            return Object.entries(map)
                                .filter(([, qty]) => Number(qty) > 0)
                                .map(([key, qty]) => [key, Number(qty)]);
                        },
                        formatSide(map) {
                            const parts = this.activeEntries(map)
                                .map(([key, qty]) => `${qty}× ${this.labels[key] ?? key}`);
                            return parts.length > 0 ? parts.join(', ') : 'brak';
                        },
                        totalFor(map) {
                            return Object.entries(map).reduce((sum, [key, qty]) => sum + (this.values[key] ?? 0) * (Number(qty) || 0), 0);
                        },
                        giveTotal() {
                            return this.totalFor(this.give);
                        },
                        receiveTotal() {
                            return this.totalFor(this.receive);
                        },
                        hasOverlap() {
                            return Object.keys(this.give).some((k) => this.give[k] > 0 && this.receive[k] > 0);
                        },
                        involvesGuardDog() {
                            const keys = [
                                ...this.activeEntries(this.give).map(([key]) => key),
                                ...this.activeEntries(this.receive).map(([key]) => key),
                            ];
                            return keys.some((key) => this.guardDogs.includes(key));
                        },
                        maxValue(map) {
                            return this.activeEntries(map).reduce(
                                (max, [key]) => Math.max(max, this.values[key] ?? 0),
                                0,
                            );
                        },
                        isValidDowngrade() {
                            const giveEntries = this.activeEntries(this.give);
                            const receiveEntries = this.activeEntries(this.receive);

                            if (giveEntries.length === 0 || receiveEntries.length === 0) {
                                return true;
                            }

                            if (this.involvesGuardDog()) {
                                return true;
                            }

                            if (this.maxValue(this.give) <= this.maxValue(this.receive)) {
                                return true;
                            }

                            if (giveEntries.length !== 1 || receiveEntries.length !== 1) {
                                return false;
                            }

                            const [giveKey, giveQty] = giveEntries[0];
                            const [receiveKey, receiveQty] = receiveEntries[0];
                            const target = this.downgradeRules[giveKey] ?? null;

                            return giveQty === 1
                                && target !== null
                                && target.animal === receiveKey
                                && target.count === receiveQty;
                        },
                        hasInvalidDowngrade() {
                            const g = this.giveTotal();
                            const r = this.receiveTotal();
                            return g > 0 && r > 0 && g === r && ! this.hasOverlap() && ! this.isValidDowngrade();
                        },
                        canSubmit() {
                            const g = this.giveTotal();
                            const r = this.receiveTotal();
                            return g > 0 && r > 0 && g === r && ! this.hasOverlap() && this.isValidDowngrade();
                        },
                        increment(side, key) {
                            const limit = side === 'give' ? (this.herdLimits[key] ?? 0) : (this.bankLimits[key] ?? 0);
                            if (this[side][key] < limit) {
                                this[side][key]++;
                            }
                        },
                        decrement(side, key) {
                            if (this[side][key] > 0) {
                                this[side][key]--;
                            }
                        },
                        reset() {
                            Object.keys(this.give).forEach((k) => { this.give[k] = 0; });
                            Object.keys(this.receive).forEach((k) => { this.receive[k] = 0; });
                        }
                    }"
                    class="border-t border-zinc-200/80 pt-3 dark:border-zinc-700/70"
                    data-test="trade-form"
                >
                    <button
                        type="button"
                        x-on:click="showCustomTrade = ! showCustomTrade"
                        x-bind:aria-expanded="showCustomTrade.toString()"
                        data-test="toggle-custom-trade-button"
                        class="flex w-full items-center justify-between rounded-lg px-2 py-1.5 text-sm font-medium text-zinc-700 hover:bg-zinc-100 dark:text-zinc-200 dark:hover:bg-zinc-800"
                    >
                        <span>Własna wymiana / rozmiana</span>
                        <span x-text="showCustomTrade ? '▲' : '▼'" class="text-xs text-zinc-400"></span>
                    </button>

                    <div x-show="showCustomTrade" x-cloak class="mt-3 space-y-4">
                        <div class="grid gap-3 md:grid-cols-2">
                            {{-- Give side (only owned animals >= 1) --}}
                            <div class="space-y-2 rounded-xl border border-zinc-200 bg-zinc-50 p-3 dark:border-zinc-700 dark:bg-zinc-800/40" data-test="custom-trade-give">
                                <flux:heading size="xs" class="tracking-wider uppercase">Oddajesz</flux:heading>

                                @forelse ($ownedAnimals as $animal)
                                    <div
                                        wire:key="give-row-{{ $animal->value }}"
                                        class="flex items-center justify-between gap-2"
                                        data-test="give-animal-{{ $animal->value }}"
                                    >
                                        <div class="flex min-w-0 items-center gap-2">
                                            <x-animal-icon :name="$animal->value" class="size-5 shrink-0 text-zinc-600 dark:text-zinc-300" />
                                            <div class="min-w-0">
                                                <div class="truncate text-xs font-medium text-zinc-900 dark:text-zinc-100">
                                                    {{ $animal->label() }}
                                                    <span class="text-zinc-400">({{ $animal->rabbitValue() }})</span>
                                                </div>
                                                <div class="text-[11px] text-zinc-500 dark:text-zinc-400">
                                                    Masz: {{ $this->playerHerdCount($animal) }}
                                                </div>
                                            </div>
                                        </div>

                                        <div class="flex shrink-0 items-center gap-1">
                                            <button
                                                type="button"
                                                x-on:click="decrement('give', '{{ $animal->value }}')"
                                                aria-label="Mniej: {{ $animal->label() }}"
                                                class="flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-zinc-300 bg-white text-lg font-semibold text-zinc-700 hover:bg-zinc-100 active:scale-95 dark:border-zinc-600 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-700"
                                            >−</button>
                                            <span
                                                x-text="give['{{ $animal->value }}']"
                                                class="w-7 text-center text-sm font-bold tabular-nums text-zinc-900 dark:text-zinc-100"
                                            >0</span>
                                            <button
                                                type="button"
                                                x-on:click="increment('give', '{{ $animal->value }}')"
                                                aria-label="Więcej: {{ $animal->label() }}"
                                                class="flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-zinc-300 bg-white text-lg font-semibold text-zinc-700 hover:bg-zinc-100 active:scale-95 dark:border-zinc-600 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-700"
                                            >+</button>
                                        </div>
                                    </div>
                                @empty
                                    <p class="text-xs text-zinc-500 dark:text-zinc-400">Brak zwierząt w stadzie do oddania.</p>
                                @endforelse
                            </div>

                            {{-- Receive side --}}
                            <div class="space-y-2 rounded-xl border border-zinc-200 bg-zinc-50 p-3 dark:border-zinc-700 dark:bg-zinc-800/40" data-test="custom-trade-receive">
                                <flux:heading size="xs" class="tracking-wider uppercase">Otrzymujesz</flux:heading>

                                @foreach (Animal::cases() as $animal)
                                    @php
                                        $bankAvailable = $this->bankCount($animal);
                                    @endphp
                                    <div
                                        wire:key="receive-row-{{ $animal->value }}"
                                        class="flex items-center justify-between gap-2"
                                        data-test="receive-animal-{{ $animal->value }}"
                                    >
                                        <div class="flex min-w-0 items-center gap-2">
                                            <x-animal-icon :name="$animal->value" class="size-5 shrink-0 text-zinc-600 dark:text-zinc-300" />
                                            <div class="min-w-0">
                                                <div class="truncate text-xs font-medium text-zinc-900 dark:text-zinc-100">
                                                    {{ $animal->label() }}
                                                    <span class="text-zinc-400">({{ $animal->rabbitValue() }})</span>
                                                </div>
                                                <div class="text-[11px] text-zinc-500 dark:text-zinc-400">
                                                    Bank: {{ $bankAvailable }}
                                                </div>
                                            </div>
                                        </div>

                                        <div class="flex shrink-0 items-center gap-1">
                                            <button
                                                type="button"
                                                x-on:click="decrement('receive', '{{ $animal->value }}')"
                                                aria-label="Mniej: {{ $animal->label() }}"
                                                class="flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-zinc-300 bg-white text-lg font-semibold text-zinc-700 hover:bg-zinc-100 active:scale-95 dark:border-zinc-600 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-700"
                                            >−</button>
                                            <span
                                                x-text="receive['{{ $animal->value }}']"
                                                class="w-7 text-center text-sm font-bold tabular-nums text-zinc-900 dark:text-zinc-100"
                                            >0</span>
                                            <button
                                                type="button"
                                                x-on:click="increment('receive', '{{ $animal->value }}')"
                                                aria-label="Więcej: {{ $animal->label() }}"
                                                class="flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-zinc-300 bg-white text-lg font-semibold text-zinc-700 hover:bg-zinc-100 active:scale-95 dark:border-zinc-600 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-700"
                                            >+</button>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>

                        {{-- Live balance bar --}}
                        <div
                            class="flex flex-col gap-3 rounded-xl border p-3 sm:flex-row sm:items-center sm:justify-between"
                            x-bind:class="canSubmit() ? 'border-emerald-300 bg-emerald-50/70 dark:border-emerald-700 dark:bg-emerald-950/30' : 'border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800/50'"
                            data-test="trade-balance-bar"
                        >
                            <div class="flex flex-col gap-1 text-xs text-zinc-700 dark:text-zinc-200">
                                <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5">
                                    <span>
                                        Oddajesz:
                                        <strong class="font-semibold" x-text="formatSide(give)">brak</strong>
                                        <span class="text-zinc-500 dark:text-zinc-400">(wartość: <span class="tabular-nums" x-text="giveTotal()">0</span>)</span>
                                    </span>
                                    <span class="text-zinc-400">→</span>
                                    <span>
                                        Otrzymujesz:
                                        <strong class="font-semibold" x-text="formatSide(receive)">brak</strong>
                                        <span class="text-zinc-500 dark:text-zinc-400">(wartość: <span class="tabular-nums" x-text="receiveTotal()">0</span>)</span>
                                    </span>
                                </div>
                                <span x-show="hasOverlap()" x-cloak class="font-semibold text-red-600 dark:text-red-400">
                                    Nie możesz wymieniać tego samego gatunku.
                                </span>
                                <span x-show="hasInvalidDowngrade()" x-cloak class="font-semibold text-red-600 dark:text-red-400" data-test="invalid-downgrade-warning">
                                    Rozmienienie w dół jest dozwolone tylko o jeden poziom dla 1 szt. (np. 1× Koń → 2× Krowa, 1× Krowa → 3× Świnia, 1× Świnia → 2× Owca, 1× Owca → 6× Królik).
                                </span>
                            </div>

                            <div class="flex items-center gap-2">
                                <flux:button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    x-on:click="reset()"
                                >
                                    Wyczyść
                                </flux:button>

                                <flux:button
                                    type="button"
                                    variant="primary"
                                    size="sm"
                                    x-bind:disabled="! canSubmit()"
                                    x-on:click="$wire.submitTrade(give, receive)"
                                    wire:loading.attr="disabled"
                                    wire:target="submitTrade"
                                    data-test="confirm-trade-button"
                                >
                                    Zatwierdź wymianę
                                </flux:button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        {{-- Sticky bottom action bar --}}
        <div
            class="sticky bottom-0 z-20 -mx-1 rounded-t-2xl border border-zinc-200 bg-white/95 p-2.5 shadow-lg backdrop-blur dark:border-zinc-700 dark:bg-zinc-900/95 sm:mx-0 sm:rounded-xl sm:p-3 sm:shadow-xs"
            data-test="sticky-action-bar"
        >
            @if ($game->phase === TurnPhase::Trade)
                <flux:button
                    type="button"
                    variant="outline"
                    class="min-h-11 w-full"
                    wire:click="skipTrade"
                    wire:loading.attr="disabled"
                    wire:target="skipTrade,quickTrade,submitTrade"
                    data-test="skip-trade-button"
                >
                    <span wire:loading.remove wire:target="skipTrade">Pomiń wymianę</span>
                    <span wire:loading wire:target="skipTrade">Przechodzenie do rzutu...</span>
                </flux:button>
            @elseif ($game->phase === TurnPhase::Roll)
                <flux:button
                    type="button"
                    variant="primary"
                    class="min-h-12 w-full text-base font-semibold"
                    wire:click="roll"
                    wire:loading.attr="disabled"
                    wire:target="roll"
                    data-test="roll-dice-button"
                >
                    <span wire:loading.remove wire:target="roll">Rzuć kośćmi</span>
                    <span wire:loading wire:target="roll">Rzucanie kośćmi...</span>
                </flux:button>
            @endif
        </div>
    @elseif ($game->status === GameStatus::InProgress)
        <div
            class="rounded-xl border border-zinc-200 bg-zinc-50 p-4 text-sm text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800/60 dark:text-zinc-300"
            data-test="waiting-for-turn-panel"
        >
            @if ($this->currentPlayer->result !== null)
                Zakończyłeś już udział w tej partii.
            @else
                Oczekiwanie na ruch gracza: {{ $isPvpBoard ? $activeTurnPlayerName : "Miejsce {$game->current_seat}" }}.
            @endif
        </div>
    @endif

    @endif

    @if (! $isWaiting)
    {{-- Bank modal / drawer --}}
    <flux:modal name="bank-panel" class="w-full max-w-md" data-test="bank-panel">
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">Bank</flux:heading>
                <flux:subheading>Liczba zwierząt pozostałych w puli banku.</flux:subheading>
            </div>

            <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3">
                @foreach (Animal::cases() as $animal)
                    <div
                        wire:key="bank-{{ $animal->value }}"
                        data-test="bank-{{ $animal->value }}"
                        class="flex items-center justify-between gap-2 rounded-xl border border-zinc-200 bg-zinc-50 px-3 py-2.5 dark:border-zinc-700 dark:bg-zinc-800/60"
                    >
                        <div class="flex min-w-0 items-center gap-2">
                            <x-animal-icon :name="$animal->value" class="size-5 shrink-0 text-zinc-600 dark:text-zinc-300" />
                            <span class="truncate text-xs text-zinc-600 dark:text-zinc-300">{{ $animal->label() }}</span>
                        </div>
                        <span class="text-sm font-bold tabular-nums text-zinc-900 dark:text-zinc-100">
                            {{ $this->bankCount($animal) }}
                        </span>
                    </div>
                @endforeach
            </div>

            <div class="flex justify-end">
                <flux:modal.close>
                    <flux:button variant="ghost" type="button">Zamknij</flux:button>
                </flux:modal.close>
            </div>
        </div>
    </flux:modal>

    @if ($isPvpBoard)
        @foreach ($opponents as $opponent)
            @php
                $opponentProgress = $this->seatFarmProgress($opponent->seat);
                $opponentLeft = $this->hasOpponentLeft($opponent);
                $opponentName = $this->playerDisplayName($opponent);
            @endphp
            <flux:modal
                wire:key="opponent-herd-modal-{{ $opponent->seat }}"
                name="opponent-herd-{{ $opponent->seat }}"
                class="w-full max-w-md"
                data-test="opponent-herd-modal-{{ $opponent->seat }}"
            >
                <div class="space-y-4">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <flux:heading size="lg" class="truncate">{{ $opponentName }}</flux:heading>
                            <flux:subheading>
                                Miejsce {{ $opponent->seat }} · {{ $opponentProgress }}/5 gatunków
                            </flux:subheading>
                        </div>

                        @if ($opponentLeft)
                            <flux:badge size="sm" color="zinc">Opuścił</flux:badge>
                        @endif
                    </div>

                    <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3">
                        @foreach (Animal::cases() as $animal)
                            <div
                                wire:key="opponent-{{ $opponent->seat }}-herd-{{ $animal->value }}"
                                data-test="opponent-herd-{{ $opponent->seat }}-{{ $animal->value }}"
                                class="flex items-center justify-between gap-2 rounded-xl border border-zinc-200 bg-zinc-50 px-3 py-2.5 dark:border-zinc-700 dark:bg-zinc-800/60"
                            >
                                <div class="flex min-w-0 items-center gap-2">
                                    <x-animal-icon :name="$animal->value" class="size-5 shrink-0 text-zinc-600 dark:text-zinc-300" />
                                    <span class="truncate text-xs text-zinc-600 dark:text-zinc-300">{{ $animal->label() }}</span>
                                </div>
                                <span class="text-sm font-bold tabular-nums text-zinc-900 dark:text-zinc-100">
                                    {{ $this->seatHerdCount($opponent->seat, $animal) }}
                                </span>
                            </div>
                        @endforeach
                    </div>

                    <div class="flex justify-end">
                        <flux:modal.close>
                            <flux:button variant="ghost" type="button">Zamknij</flux:button>
                        </flux:modal.close>
                    </div>
                </div>
            </flux:modal>
        @endforeach
    @endif
    @endif

    {{-- End-game modal (single instance) --}}
    @if ($showEndGameModal)
        <div
            wire:key="end-game-modal-{{ $game->id }}"
            x-data="{ showVictoryModal: true }"
            x-show="showVictoryModal"
            x-cloak
            x-on:keydown.escape.window="showVictoryModal = false"
            class="fixed inset-0 z-50 flex items-center justify-center bg-zinc-950/60 p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="victory-modal-title"
            data-test="victory-modal"
        >
            <div
                @class([
                    'w-full max-w-md space-y-6 rounded-2xl border bg-white p-6 shadow-xl dark:bg-zinc-900',
                    'border-emerald-200 dark:border-emerald-800' => $hasWon,
                    'border-zinc-200 dark:border-zinc-700' => ! $hasWon,
                ])
                x-on:click.outside="showVictoryModal = false"
            >
                <div class="space-y-2">
                    @if ($hasWon)
                        <flux:badge color="emerald" size="sm">Zwycięstwo</flux:badge>
                        <flux:heading id="victory-modal-title" size="xl">Gratulacje! Wygrałeś!</flux:heading>
                        <flux:subheading>
                            Skompletowałeś całe stado wszystkich 5 gatunków hodowlanych: królika, owcę, świnię, krowę i konia.
                        </flux:subheading>
                    @else
                        <flux:badge color="zinc" size="sm">Koniec gry</flux:badge>
                        <flux:heading id="victory-modal-title" size="xl">
                            {{ $winnerName ? "Wygrał gracz: {$winnerName}" : 'Koniec gry' }}
                        </flux:heading>
                        <flux:subheading>
                            Partia została zakończona — zwycięzca skompletował wszystkie 5 gatunków hodowlanych.
                        </flux:subheading>
                    @endif
                </div>

                <div class="rounded-xl border border-zinc-200 bg-zinc-50 p-4 dark:border-zinc-700 dark:bg-zinc-800/70">
                    <flux:text class="text-xs uppercase text-zinc-500 dark:text-zinc-400">Liczba rozegranych tur</flux:text>
                    <flux:heading size="xl" class="mt-1">{{ $game->turn_count }}</flux:heading>
                </div>

                <div class="flex flex-wrap justify-end gap-3">
                    <flux:button
                        variant="ghost"
                        type="button"
                        x-on:click="showVictoryModal = false"
                        data-test="close-victory-modal"
                    >
                        Zobacz planszę
                    </flux:button>

                    <flux:button
                        variant="primary"
                        href="{{ route('lobby') }}"
                        data-test="victory-lobby-link"
                    >
                        Wróć do lobby
                    </flux:button>
                </div>
            </div>
        </div>
    @endif

    {{-- Abandon confirmation modal --}}
    @if ($this->canAbandon())
        <flux:modal name="abandon-game" class="max-w-md">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">Opuść grę</flux:heading>
                    <flux:subheading>
                        {{ $this->abandonModalMessage() }}
                    </flux:subheading>
                </div>

                <div class="flex justify-end gap-3">
                    <flux:modal.close>
                        <flux:button variant="ghost" type="button">Anuluj</flux:button>
                    </flux:modal.close>

                    <flux:button
                        variant="danger"
                        type="button"
                        wire:click="abandon"
                        wire:loading.attr="disabled"
                        wire:target="abandon"
                        data-test="confirm-abandon-game-button"
                    >
                        Opuść grę
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</section>

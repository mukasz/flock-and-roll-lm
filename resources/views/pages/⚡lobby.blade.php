<?php

use App\Domain\Game\Actions\JoinGameAction;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Models\Game;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Lobby gier')] class extends Component {
    public bool $onlyActive = true;

    /**
     * Get the list of games for the authenticated user.
     *
     * @return Collection<int, Game>
     */
    #[Computed]
    public function games(): Collection
    {
        $userId = Auth::id();

        $query = Game::query()
            ->whereHas('players', fn ($q) => $q->where('user_id', $userId))
            ->with(['players' => fn ($q) => $q->where('user_id', $userId)])
            ->withCount('players')
            ->latest('id');

        if ($this->onlyActive) {
            $query->whereNotIn('status', [
                GameStatus::Finished->value,
                GameStatus::Abandoned->value,
            ]);
        }

        return $query->get();
    }

    /**
     * Get the contextual action button label for a game row based on its status.
     */
    public function actionLabel(Game $game): string
    {
        return match ($game->status) {
            GameStatus::Waiting => 'Poczekalnia',
            GameStatus::InProgress => 'Wróć do gry',
            GameStatus::Finished, GameStatus::Abandoned => 'Podgląd',
        };
    }

    /**
     * Format the players counter label for a game row.
     */
    public function playersLabel(Game $game): string
    {
        if ($game->mode !== GameMode::Pvp) {
            return '—';
        }

        $count = (int) $game->players_count;

        return $count.'/'.JoinGameAction::MAX_PLAYERS.' graczy';
    }
}; ?>

<section class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    @if (session('status'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300" data-test="lobby-status-alert">
            {{ session('status') }}
        </div>
    @endif

    @if (session('error'))
        <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/50 dark:text-red-300" role="alert" data-test="lobby-error-alert">
            {{ session('error') }}
        </div>
    @endif

    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl">Lobby gier</flux:heading>
            <flux:subheading>Przeglądaj swoje partie lub utwórz nową grę.</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <form method="POST" action="{{ route('games.store') }}">
                @csrf
                <input type="hidden" name="mode" value="{{ GameMode::Pvp->value }}" />
                <flux:button variant="outline" type="submit" icon="users" data-test="create-pvp-game-button">
                    Nowa gra PvP
                </flux:button>
            </form>

            <flux:modal.trigger name="create-game">
                <flux:button variant="primary" icon="plus" data-test="open-create-game-modal">
                    Nowa gra
                </flux:button>
            </flux:modal.trigger>
        </div>
    </div>

    <div class="flex items-center justify-between rounded-xl border border-zinc-200 bg-zinc-50 px-4 py-3 dark:border-zinc-700 dark:bg-zinc-900">
        <flux:checkbox
            wire:model.live="onlyActive"
            label="Tylko aktywne gry"
            data-test="only-active-filter"
        />
        <flux:text class="text-sm">
            Liczba gier: {{ $this->games->count() }}
        </flux:text>
    </div>

    @if ($this->games->isEmpty())
        <div class="rounded-xl border border-dashed border-zinc-300 p-8 text-center dark:border-zinc-700">
            <flux:heading size="lg">Brak gier do wyświetlenia</flux:heading>
            <flux:text class="mt-2">
                @if ($this->onlyActive)
                    Nie masz obecnie aktywnych gier. Odznacz filtr powyżej lub utwórz nową grę.
                @else
                    Nie masz jeszcze żadnych gier. Kliknij „Nowa gra”, aby utworzyć pierwszą partię.
                @endif
            </flux:text>
        </div>
    @else
        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
            <table class="min-w-full divide-y divide-zinc-200 text-left text-sm dark:divide-zinc-700">
                <thead class="bg-zinc-50 text-xs uppercase text-zinc-500 dark:bg-zinc-900 dark:text-zinc-400">
                    <tr>
                        <th scope="col" class="px-4 py-3 font-medium">Kod gry</th>
                        <th scope="col" class="px-4 py-3 font-medium">Tryb</th>
                        <th scope="col" class="px-4 py-3 font-medium">Gracze</th>
                        <th scope="col" class="px-4 py-3 font-medium">Status</th>
                        <th scope="col" class="px-4 py-3 font-medium">Wynik gracza</th>
                        <th scope="col" class="px-4 py-3 font-medium">Data utworzenia</th>
                        <th scope="col" class="px-4 py-3 text-right font-medium">Akcja</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 bg-white dark:divide-zinc-700 dark:bg-zinc-800">
                    @foreach ($this->games as $game)
                        @php($player = $game->players->first())
                        <tr wire:key="game-{{ $game->id }}">
                            <td class="px-4 py-3 font-mono font-semibold">
                                <a href="{{ route('games.show', $game) }}" class="hover:underline" data-test="game-code-link-{{ $game->code }}">
                                    {{ $game->code }}
                                </a>
                            </td>
                            <td class="px-4 py-3">{{ $game->mode->label() }}</td>
                            <td class="px-4 py-3 text-zinc-600 dark:text-zinc-300" data-test="game-players-count-{{ $game->code }}">
                                {{ $this->playersLabel($game) }}
                            </td>
                            <td class="px-4 py-3">
                                <flux:badge size="sm">{{ $game->status->label() }}</flux:badge>
                            </td>
                            <td class="px-4 py-3">{{ $player?->result?->label() ?? '—' }}</td>
                            <td class="px-4 py-3 text-zinc-500 dark:text-zinc-400">
                                {{ $game->created_at?->format('Y-m-d H:i') }}
                            </td>
                            <td class="px-4 py-3 text-right">
                                @if ($game->status->isActive())
                                    <flux:button
                                        href="{{ route('games.show', $game) }}"
                                        variant="primary"
                                        size="sm"
                                        data-test="resume-game-{{ $game->code }}"
                                    >
                                        {{ $this->actionLabel($game) }}
                                    </flux:button>
                                @else
                                    <flux:button
                                        href="{{ route('games.show', $game) }}"
                                        variant="ghost"
                                        size="sm"
                                        data-test="view-game-{{ $game->code }}"
                                    >
                                        {{ $this->actionLabel($game) }}
                                    </flux:button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <flux:modal name="create-game" class="max-w-md">
        <form method="POST" action="{{ route('games.store') }}" class="space-y-6">
            @csrf

            <div>
                <flux:heading size="lg">Nowa gra</flux:heading>
                <flux:subheading>Wybierz tryb rozgrywki Flock &amp; Roll.</flux:subheading>
            </div>

            <div class="space-y-3">
                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-zinc-200 p-4 has-[:checked]:border-zinc-900 has-[:checked]:bg-zinc-50 dark:border-zinc-700 dark:has-[:checked]:border-white dark:has-[:checked]:bg-zinc-900">
                    <input
                        type="radio"
                        name="mode"
                        value="{{ GameMode::Single->value }}"
                        checked
                        class="mt-1"
                        data-test="mode-single"
                    />
                    <div class="flex flex-1 flex-col gap-1">
                        <span class="text-sm font-medium">{{ GameMode::Single->label() }}</span>
                        <span class="text-xs text-zinc-500 dark:text-zinc-400">
                            Rozgrywka jednoosobowa przeciwko bankowi.
                        </span>
                    </div>
                </label>

                <label class="flex cursor-not-allowed items-start gap-3 rounded-xl border border-zinc-200 p-4 opacity-60 dark:border-zinc-700">
                    <input
                        type="radio"
                        name="mode"
                        value="{{ GameMode::Ai->value }}"
                        disabled
                        class="mt-1"
                        data-test="mode-ai"
                    />
                    <div class="flex flex-1 items-center justify-between gap-2">
                        <div class="flex flex-col gap-1">
                            <span class="text-sm font-medium">{{ GameMode::Ai->label() }}</span>
                            <span class="text-xs text-zinc-500 dark:text-zinc-400">
                                Rozgrywka przeciwko automatycznemu graczowi.
                            </span>
                        </div>
                        <flux:badge size="sm">Wkrótce</flux:badge>
                    </div>
                </label>

                <label class="flex cursor-pointer items-start gap-3 rounded-xl border border-zinc-200 p-4 has-[:checked]:border-zinc-900 has-[:checked]:bg-zinc-50 dark:border-zinc-700 dark:has-[:checked]:border-white dark:has-[:checked]:bg-zinc-900">
                    <input
                        type="radio"
                        name="mode"
                        value="{{ GameMode::Pvp->value }}"
                        class="mt-1"
                        data-test="mode-pvp"
                    />
                    <div class="flex flex-1 flex-col gap-1">
                        <span class="text-sm font-medium">{{ GameMode::Pvp->label() }}</span>
                        <span class="text-xs text-zinc-500 dark:text-zinc-400">
                            Pokój wieloosobowy dla 2–5 graczy online.
                        </span>
                    </div>
                </label>

                @error('mode')
                    <flux:text class="text-sm text-red-600 dark:text-red-400">{{ $message }}</flux:text>
                @enderror
            </div>

            <div class="flex justify-end">
                <flux:button variant="primary" type="submit" data-test="start-game-button">
                    Rozpocznij grę
                </flux:button>
            </div>
        </form>
    </flux:modal>
</section>

<?php

use App\Domain\Game\Actions\CreateGameAction;
use App\Domain\Game\Enums\GameStatus;
use App\Models\Game;
use App\Models\User;
use Flux\Flux;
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
     * Create a new stubbed game and refresh the lobby list.
     */
    public function createGame(CreateGameAction $action): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $game = $action->execute($user);

        unset($this->games);

        Flux::modal('create-game')->close();
        Flux::toast(variant: 'success', text: "Utworzono grę o kodzie {$game->code}.");
    }
}; ?>

<section class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl">Lobby gier</flux:heading>
            <flux:subheading>Przeglądaj swoje partie lub utwórz nową grę.</flux:subheading>
        </div>

        <flux:modal.trigger name="create-game">
            <flux:button variant="primary" icon="plus" data-test="open-create-game-modal">
                Nowa gra
            </flux:button>
        </flux:modal.trigger>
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
                        <th scope="col" class="px-4 py-3 font-medium">Status</th>
                        <th scope="col" class="px-4 py-3 font-medium">Wynik gracza</th>
                        <th scope="col" class="px-4 py-3 font-medium">Data utworzenia</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 bg-white dark:divide-zinc-700 dark:bg-zinc-800">
                    @foreach ($this->games as $game)
                        @php($player = $game->players->first())
                        <tr wire:key="game-{{ $game->id }}">
                            <td class="px-4 py-3 font-mono font-semibold">{{ $game->code }}</td>
                            <td class="px-4 py-3">{{ $game->mode->label() }}</td>
                            <td class="px-4 py-3">
                                <flux:badge size="sm">{{ $game->status->label() }}</flux:badge>
                            </td>
                            <td class="px-4 py-3">{{ $player?->result?->label() ?? '—' }}</td>
                            <td class="px-4 py-3 text-zinc-500 dark:text-zinc-400">
                                {{ $game->created_at?->format('Y-m-d H:i') }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <flux:modal name="create-game" class="max-w-md">
        <form wire:submit="createGame" class="space-y-6">
            <div>
                <flux:heading size="lg">Nowa gra</flux:heading>
                <flux:subheading>Utwórz nową partię Flock &amp; Roll.</flux:subheading>
            </div>

            <div class="flex justify-end">
                <flux:button variant="primary" type="submit" data-test="start-game-button">
                    Rozpocznij grę
                </flux:button>
            </div>
        </form>
    </flux:modal>
</section>

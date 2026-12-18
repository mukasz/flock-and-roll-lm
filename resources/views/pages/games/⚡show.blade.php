<?php

use App\Domain\Game\Enums\GameStatus;
use App\Models\Game;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Plansza gry')] class extends Component {
    public Game $game;

    /**
     * Authorize the authenticated participant and bind the game.
     */
    public function mount(Game $game): void
    {
        $isParticipant = $game->players()
            ->where('user_id', Auth::id())
            ->exists();

        abort_unless($isParticipant, 403);

        $this->game = $game;
    }

    /**
     * Determine whether the game can currently be abandoned.
     */
    public function canAbandon(): bool
    {
        return in_array($this->game->status, [GameStatus::InProgress, GameStatus::Waiting], true);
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

<?php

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
}; ?>

<section class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl">Partia {{ $game->code }}</flux:heading>
            <flux:subheading>{{ $game->mode->label() }}</flux:subheading>
        </div>

        <flux:badge size="sm">{{ $game->status->label() }}</flux:badge>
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
</section>

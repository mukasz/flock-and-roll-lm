<?php

namespace App\Domain\Game\Actions;

use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Models\Game;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateGameAction
{
    /**
     * Create a new stubbed single-player game for the given user inside a transaction.
     */
    public function execute(User $user): Game
    {
        return DB::transaction(function () use ($user): Game {
            $game = Game::query()->create([
                'code' => $this->generateUniqueCode(),
                'mode' => GameMode::Single,
                'status' => GameStatus::Abandoned,
            ]);

            $game->players()->create([
                'user_id' => $user->id,
                'seat' => 1,
                'result' => GameResult::Loss,
            ]);

            return $game;
        });
    }

    /**
     * Generate a unique 6-character alphanumeric game code.
     */
    private function generateUniqueCode(): string
    {
        do {
            $code = Str::upper(Str::random(6));
        } while (Game::query()->where('code', $code)->exists());

        return $code;
    }
}

<?php

namespace App\Domain\Game\Actions;

use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Models\Game;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateGameAction
{
    private const int MAX_CODE_ATTEMPTS = 5;

    /**
     * Create a new stubbed single-player game for the given user inside a transaction.
     */
    public function execute(User $user): Game
    {
        for ($attempt = 1; $attempt <= self::MAX_CODE_ATTEMPTS; $attempt++) {
            try {
                return DB::transaction(function () use ($user): Game {
                    $game = Game::query()->create([
                        'code' => $this->generateCode(),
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
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === self::MAX_CODE_ATTEMPTS) {
                    throw $exception;
                }
            }
        }

        throw new \RuntimeException('Failed to generate a unique game code.');
    }

    /**
     * Generate a 6-character alphanumeric game code.
     */
    private function generateCode(): string
    {
        return Str::upper(Str::random(6));
    }
}

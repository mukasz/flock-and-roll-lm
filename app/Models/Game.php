<?php

namespace App\Models;

use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use Database\Factories\GameFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $code
 * @property GameMode $mode
 * @property GameStatus $status
 * @property TurnPhase $phase
 * @property int $turn_count
 * @property int $current_seat
 * @property array<string, mixed>|null $state
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, GamePlayer> $players
 */
#[Fillable(['code', 'mode', 'status', 'phase', 'turn_count', 'current_seat', 'state'])]
class Game extends Model
{
    /** @use HasFactory<GameFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mode' => GameMode::class,
            'status' => GameStatus::class,
            'phase' => TurnPhase::class,
            'turn_count' => 'integer',
            'current_seat' => 'integer',
            'state' => 'array',
        ];
    }

    /**
     * Get the players participating in the game.
     *
     * @return HasMany<GamePlayer, $this>
     */
    public function players(): HasMany
    {
        return $this->hasMany(GamePlayer::class);
    }
}

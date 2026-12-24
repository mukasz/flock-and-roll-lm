<?php

namespace Tests\Unit\Domain\Game;

use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\BotDifficulty;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Domain\Game\Strategies\AiGameStrategy;
use App\Domain\Game\Strategies\PvpGameStrategy;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiGameStrategyTest extends TestCase
{
    use RefreshDatabase;

    private function makeStrategy(): AiGameStrategy
    {
        return new AiGameStrategy(new PvpGameStrategy);
    }

    public function test_bot_difficulty_easy_provides_polish_label(): void
    {
        $this->assertSame('easy', BotDifficulty::Easy->value);
        $this->assertSame('Łatwy', BotDifficulty::Easy->label());
    }

    public function test_mode_initial_status_and_initial_state_cover_two_seats(): void
    {
        $strategy = $this->makeStrategy();

        $this->assertSame(GameMode::Ai, $strategy->mode());
        $this->assertSame(GameStatus::InProgress, $strategy->initialStatus());

        $stateArray = $strategy->initialState();
        $this->assertEquals(GameState::initial([1, 2])->toArray(), $stateArray);

        $state = GameState::fromArray($stateArray);
        $this->assertSame(Animal::Rabbit->bankLimit() - 2, $state->bankCount(Animal::Rabbit));
        $this->assertSame(1, $state->herdCount(1, Animal::Rabbit));
        $this->assertSame(1, $state->herdCount(2, Animal::Rabbit));
    }

    public function test_create_players_seeds_human_seat_1_and_bot_seat_2(): void
    {
        $creator = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Ai,
            'status' => GameStatus::InProgress,
        ]);

        $this->makeStrategy()->createPlayers($game, $creator);

        $players = GamePlayer::query()
            ->where('game_id', $game->id)
            ->orderBy('seat')
            ->get();

        $this->assertCount(2, $players);

        $human = $players->get(0);
        $this->assertNotNull($human);
        $this->assertSame($creator->id, $human->user_id);
        $this->assertSame(1, $human->seat);
        $this->assertFalse($human->is_ai);
        $this->assertNull($human->result);

        $bot = $players->get(1);
        $this->assertNotNull($bot);
        $this->assertNull($bot->user_id);
        $this->assertSame(2, $bot->seat);
        $this->assertTrue($bot->is_ai);
        $this->assertNull($bot->result);
    }

    public function test_end_turn_rotates_between_seat_1_and_seat_2_and_increments_turn_on_wrap(): void
    {
        $game = Game::factory()->create([
            'mode' => GameMode::Ai,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Roll,
            'turn_count' => 1,
            'current_seat' => 1,
            'state' => GameState::initial([1, 2])->toArray(),
        ]);

        $human = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'seat' => 1,
            'is_ai' => false,
            'result' => null,
        ]);
        $bot = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => null,
            'seat' => 2,
            'is_ai' => true,
            'result' => null,
        ]);

        $strategy = $this->makeStrategy();

        $strategy->endTurn($game, $human);
        $game->refresh();
        $this->assertSame(2, $game->current_seat);
        $this->assertSame(1, $game->turn_count);
        $this->assertSame(TurnPhase::Trade, $game->phase);

        $game->update(['phase' => TurnPhase::Roll]);
        $strategy->endTurn($game, $bot);
        $game->refresh();
        $this->assertSame(1, $game->current_seat);
        $this->assertSame(2, $game->turn_count);
        $this->assertSame(TurnPhase::Trade, $game->phase);
    }

    public function test_resolve_victory_marks_bot_win_and_human_loss_when_bot_completes_herd(): void
    {
        $state = GameState::initial([1, 2]);
        $state->transferFromBank(2, Animal::Sheep, 1);
        $state->transferFromBank(2, Animal::Pig, 1);
        $state->transferFromBank(2, Animal::Cow, 1);
        $state->transferFromBank(2, Animal::Horse, 1);

        $game = Game::factory()->create([
            'mode' => GameMode::Ai,
            'status' => GameStatus::InProgress,
            'turn_count' => 3,
            'current_seat' => 2,
            'state' => $state->toArray(),
        ]);

        $human = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'seat' => 1,
            'is_ai' => false,
            'result' => null,
        ]);
        $bot = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => null,
            'seat' => 2,
            'is_ai' => true,
            'result' => null,
        ]);

        $won = $this->makeStrategy()->resolveVictory($game, $bot);

        $this->assertTrue($won);
        $freshGame = $game->fresh();
        $this->assertSame(GameStatus::Finished, $freshGame->status);
        $this->assertSame(GameResult::Win, $bot->fresh()->result);
        $this->assertSame(GameResult::Loss, $human->fresh()->result);

        $log = GameState::fromArray($freshGame->state ?? [])->log();
        $this->assertCount(1, $log);
        $this->assertSame('win', $log[0]['type']);
        $this->assertSame(2, $log[0]['seat']);
    }
}

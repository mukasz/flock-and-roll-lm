<?php

namespace Tests\Feature\Game;

use App\Domain\Game\Contracts\DiceRoller;
use App\Domain\Game\DTO\GameState;
use App\Domain\Game\Enums\Animal;
use App\Domain\Game\Enums\DieFace;
use App\Domain\Game\Enums\GameMode;
use App\Domain\Game\Enums\GameResult;
use App\Domain\Game\Enums\GameStatus;
use App\Domain\Game\Enums\TurnPhase;
use App\Models\Game;
use App\Models\GamePlayer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WinConditionTest extends TestCase
{
    use RefreshDatabase;

    public function test_trade_completing_winning_herd_finishes_game_with_win_and_does_not_advance_to_roll(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Rabbit, 6);
        $state->transferFromBank(1, Animal::Pig, 1);
        $state->transferFromBank(1, Animal::Cow, 1);
        $state->transferFromBank(1, Animal::Horse, 1);

        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Trade,
            'turn_count' => 9,
            'current_seat' => 1,
            'state' => $state->toArray(),
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        // Trade 6 rabbits for 1 sheep (keeping 1 rabbit) -> completes all 5 farm animals without dogs
        $this->actingAs($user)
            ->post(route('games.action', $game), [
                'give' => ['rabbit' => '6'],
                'receive' => ['sheep' => '1'],
            ])
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHasNoErrors();

        $game->refresh();
        $player->refresh();
        $updatedState = GameState::fromArray($game->state ?? []);

        $this->assertSame(GameStatus::Finished, $game->status);
        $this->assertSame(GameResult::Win, $player->result);
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertSame(9, $game->turn_count);
        $this->assertSame(0, $updatedState->herdCount(1, Animal::SmallDog));
        $this->assertSame(0, $updatedState->herdCount(1, Animal::BigDog));
        $this->assertTrue($updatedState->hasWinningHerd(1));
        $this->assertCount(2, $updatedState->log());
        $this->assertSame('trade', $updatedState->log()[0]['type']);
        $this->assertSame('win', $updatedState->log()[1]['type']);
    }

    public function test_roll_completing_winning_herd_finishes_game_with_win_and_does_not_advance_turn(): void
    {
        $this->app->instance(DiceRoller::class, new class implements DiceRoller
        {
            public function roll(): array
            {
                return [
                    'green' => DieFace::Horse,
                    'red' => DieFace::Horse,
                ];
            }
        });

        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Sheep, 1);
        $state->transferFromBank(1, Animal::Pig, 1);
        $state->transferFromBank(1, Animal::Cow, 1);

        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Roll,
            'turn_count' => 12,
            'current_seat' => 1,
            'state' => $state->toArray(),
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        // Matching Horse pair gives 1 horse -> completes all 5 farm animals without dogs
        $this->actingAs($user)
            ->post(route('games.action', $game))
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHasNoErrors();

        $game->refresh();
        $player->refresh();
        $updatedState = GameState::fromArray($game->state ?? []);

        $this->assertSame(GameStatus::Finished, $game->status);
        $this->assertSame(GameResult::Win, $player->result);
        $this->assertSame(TurnPhase::Roll, $game->phase);
        $this->assertSame(12, $game->turn_count);
        $this->assertSame(0, $updatedState->herdCount(1, Animal::SmallDog));
        $this->assertSame(0, $updatedState->herdCount(1, Animal::BigDog));
        $this->assertTrue($updatedState->hasWinningHerd(1));
        $this->assertCount(2, $updatedState->log());
        $this->assertSame('roll', $updatedState->log()[0]['type']);
        $this->assertSame('win', $updatedState->log()[1]['type']);
    }

    public function test_roll_with_predator_removing_required_species_does_not_trigger_win(): void
    {
        $this->app->instance(DiceRoller::class, new class implements DiceRoller
        {
            public function roll(): array
            {
                return [
                    'green' => DieFace::Wolf,
                    'red' => DieFace::Sheep,
                ];
            }
        });

        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Sheep, 1);
        $state->transferFromBank(1, Animal::Pig, 1);
        $state->transferFromBank(1, Animal::Cow, 1);
        $state->transferFromBank(1, Animal::Horse, 1);

        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::InProgress,
            'phase' => TurnPhase::Roll,
            'turn_count' => 5,
            'current_seat' => 1,
            'state' => $state->toArray(),
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => null,
        ]);

        // Sheep breeds first, then Wolf removes sheep/pigs/cows -> herd is no longer complete
        $this->actingAs($user)
            ->post(route('games.action', $game))
            ->assertRedirect(route('games.show', $game));

        $game->refresh();
        $player->refresh();
        $updatedState = GameState::fromArray($game->state ?? []);

        $this->assertSame(GameStatus::InProgress, $game->status);
        $this->assertNull($player->result);
        $this->assertSame(TurnPhase::Trade, $game->phase);
        $this->assertSame(6, $game->turn_count);
        $this->assertSame(0, $updatedState->herdCount(1, Animal::Sheep));
        $this->assertSame(0, $updatedState->herdCount(1, Animal::Pig));
        $this->assertSame(0, $updatedState->herdCount(1, Animal::Cow));
        $this->assertSame(1, $updatedState->herdCount(1, Animal::Horse));
        $this->assertSame(1, $updatedState->herdCount(1, Animal::Rabbit));
    }

    public function test_subsequent_actions_are_blocked_after_victory(): void
    {
        $state = GameState::initial([1]);
        $state->transferFromBank(1, Animal::Sheep, 1);
        $state->transferFromBank(1, Animal::Pig, 1);
        $state->transferFromBank(1, Animal::Cow, 1);
        $state->transferFromBank(1, Animal::Horse, 1);

        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::Finished,
            'phase' => TurnPhase::Trade,
            'turn_count' => 8,
            'current_seat' => 1,
            'state' => $state->toArray(),
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => GameResult::Win,
        ]);

        // Attempt trade skip
        $this->actingAs($user)
            ->post(route('games.action', $game), ['skip' => '1'])
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error');

        // Attempt roll action
        $game->update(['phase' => TurnPhase::Roll]);
        $this->actingAs($user)
            ->post(route('games.action', $game))
            ->assertRedirect(route('games.show', $game))
            ->assertSessionHas('error');

        $game->refresh();
        $player->refresh();

        $this->assertSame(GameStatus::Finished, $game->status);
        $this->assertSame(GameResult::Win, $player->result);
        $this->assertSame(TurnPhase::Roll, $game->phase);
        $this->assertSame(8, $game->turn_count);
        $this->assertEquals($state->toArray(), $game->state);
    }

    public function test_game_board_renders_victory_modal_only_for_won_single_player_game(): void
    {
        $user = User::factory()->create();
        $game = Game::factory()->create([
            'mode' => GameMode::Single,
            'status' => GameStatus::Finished,
            'phase' => TurnPhase::Trade,
            'turn_count' => 11,
            'current_seat' => 1,
            'state' => GameState::initial([1])->toArray(),
        ]);
        $player = GamePlayer::factory()->create([
            'game_id' => $game->id,
            'user_id' => $user->id,
            'seat' => 1,
            'result' => GameResult::Win,
        ]);

        // First load after victory AND refresh should display victory modal and hide action buttons
        for ($i = 0; $i < 2; $i++) {
            $response = $this->actingAs($user)
                ->get(route('games.show', $game))
                ->assertOk()
                ->assertSee('victory-modal')
                ->assertSee('Gratulacje! Wygrałeś!')
                ->assertSee('11')
                ->assertSee('victory-lobby-link')
                ->assertSee('close-victory-modal')
                ->assertDontSee('trade-form')
                ->assertDontSee('roll-dice-button')
                ->assertDontSee('open-abandon-game-modal');

            $html = $response->getContent();
            $this->assertIsString($html);
            $this->assertStringContainsString('href="'.route('lobby').'"', $html);
        }

        // InProgress game must not display victory modal
        $game->update(['status' => GameStatus::InProgress]);
        $player->update(['result' => null]);

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertDontSee('victory-modal');

        // Abandoned (Loss) game must not display victory modal
        $game->update(['status' => GameStatus::Abandoned]);
        $player->update(['result' => GameResult::Loss]);

        $this->actingAs($user)
            ->get(route('games.show', $game))
            ->assertOk()
            ->assertDontSee('victory-modal');
    }
}

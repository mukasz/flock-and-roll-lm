<?php

namespace App\Http\Controllers;

use App\Domain\Game\Actions\AbandonGameAction;
use App\Domain\Game\Actions\AdvancePhaseAction;
use App\Domain\Game\Actions\CreateGameAction;
use App\Domain\Game\Actions\JoinGameAction;
use App\Domain\Game\Actions\StartGameAction;
use App\Domain\Game\Exceptions\CannotAbandonGameException;
use App\Domain\Game\Exceptions\CannotAdvancePhaseException;
use App\Domain\Game\Exceptions\CannotJoinGameException;
use App\Domain\Game\Exceptions\CannotStartGameException;
use App\Domain\Game\Exceptions\InsufficientAnimalsException;
use App\Domain\Game\Exceptions\InvalidTradeException;
use App\Http\Requests\GameActionRequest;
use App\Http\Requests\StoreGameRequest;
use App\Models\Game;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GameController extends Controller
{
    /**
     * Create a new game and redirect to its board.
     */
    public function store(StoreGameRequest $request, CreateGameAction $action): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $game = $action->execute($user, $request->gameMode());

        return redirect()->route('games.show', $game);
    }

    /**
     * Join an existing PvP waiting room by invite code and redirect to the room.
     */
    public function join(Request $request, string $code, JoinGameAction $action): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        try {
            $game = $action->execute($code, $user);
        } catch (CannotJoinGameException $exception) {
            return redirect()
                ->route('lobby')
                ->with('error', $exception->getMessage());
        }

        return redirect()->route('games.show', $game);
    }

    /**
     * Start a waiting PvP room by its host and redirect back to the board.
     */
    public function start(Request $request, Game $game, StartGameAction $action): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        try {
            $action->execute($game, $user);
        } catch (CannotStartGameException|InsufficientAnimalsException $exception) {
            return redirect()
                ->route('games.show', $game)
                ->with('error', $exception->getMessage());
        }

        return redirect()->route('games.show', $game);
    }

    /**
     * Abandon an active game and redirect to the lobby.
     */
    public function abandon(Request $request, Game $game, AbandonGameAction $action): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        try {
            $action->execute($game, $user);
        } catch (CannotAbandonGameException $exception) {
            return redirect()
                ->route('games.show', $game)
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('lobby')
            ->with('status', 'Gra została opuszczona.');
    }

    /**
     * Advance the current turn phase for the active player.
     */
    public function action(GameActionRequest $request, Game $game, AdvancePhaseAction $action): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        try {
            $action->execute($game, $user, $request->actionPayload());
        } catch (CannotAdvancePhaseException|InvalidTradeException|InsufficientAnimalsException $exception) {
            return redirect()
                ->route('games.show', $game)
                ->with('error', $exception->getMessage());
        }

        return redirect()->route('games.show', $game);
    }
}

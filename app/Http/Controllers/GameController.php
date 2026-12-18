<?php

namespace App\Http\Controllers;

use App\Domain\Game\Actions\CreateGameAction;
use App\Http\Requests\StoreGameRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;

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
}

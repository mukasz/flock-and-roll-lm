# Plan 024: Odblokowanie trybu AI w modalu „Nowa gra” i automatyczna pętla tury na planszy

- **Status:** Zaimplementowano
- **Zadanie Linear:** [SUP-45](https://linear.app/superfarmer-lite-lm/issue/SUP-45/m5-01b-modal-nowa-gra-i-automatyczna-petla-bota-na-planszy) (subtask [SUP-39](https://linear.app/superfarmer-lite-lm/issue/SUP-39/m5-01-grywalny-tryb-ja-vs-1-bot-mvp-pionowe-z-modala-nowa-gra), część 2/2 — HTTP / Livewire UI)
- **Zależność:** wymaga wcześniejszego zmergowania `SUP-44` (`plans/023-ai-mode-domain-and-bot-turn.md`)
- **Branch:** `sup-45` (osobny PR po `SUP-44`)
- **Rozmiar PR:** 3 pliki produkcyjne + testy PHPUnit

## Cel i zakres

Odblokowanie wyboru trybu `GameMode::Ai` w istniejącym modalu „Nowa gra” w `/lobby` (bez dodawania nowego przycisku w lobby) oraz automatyczne wyzwalanie ruchu bota po zakończeniu tury człowieka w `resources/views/pages/games/⚡show.blade.php`, z pełnym wyświetlaniem nazwy bota i modala końca gry.

## Lista plików do modyfikacji

1. `app/Http/Requests/StoreGameRequest.php`
   - Rozszerzyć regułę walidacji `mode` o `GameMode::Ai->value`:
     ```php
     'mode' => ['required', 'string', Rule::in([GameMode::Single->value, GameMode::Ai->value, GameMode::Pvp->value])],
     ```

2. `resources/views/pages/⚡lobby.blade.php`
   - **Nie dodawać żadnego nowego przycisku w nagłówku `/lobby`.**
   - W istniejącym modalu `<flux:modal name="create-game">` odblokować opcję radio `data-test="mode-ai"`:
     - usunąć atrybut `disabled` z `<input type="radio" name="mode" value="{{ GameMode::Ai->value }}" data-test="mode-ai" />`,
     - usunąć `opacity-60`, zmienić `cursor-not-allowed` na `cursor-pointer` oraz dodać klasy `has-[:checked]:border-zinc-900 has-[:checked]:bg-zinc-50 dark:has-[:checked]:border-white dark:has-[:checked]:bg-zinc-900`,
     - usunąć badge `Wkrótce`.
   - Opcjonalnie zaktualizować opis na: `Rozgrywka przeciwko prostemu botowi (1v1).`

3. `resources/views/pages/games/⚡show.blade.php`
   - `playerDisplayName(GamePlayer $player): string`:
     - Jeśli `$player->is_ai`, zwrócić `"Bot {$player->seat}"` (zamiast `"Miejsce {$player->seat}"`).
   - `hasGameFinished(): bool`:
     - Uwzględnić `GameMode::Ai`:
       ```php
       return in_array($this->game->mode, [GameMode::Single, GameMode::Ai, GameMode::Pvp], true)
           && $this->game->status === GameStatus::Finished;
       ```
   - `shouldPoll(): bool`:
     - Pozostaje `false` dla `GameMode::Ai` (brak zbędnego pollingu — bot wykonuje ruch synchronicznie po stronie serwera).
   - Automatyczne wyzwalanie ruchu bota:
     - Dodać metodę pomocniczą `private function runBotTurnIfNeeded(User $user, RunBotTurnAction $botTurnAction): void`, która wywołuje `$botTurnAction->execute($this->game, $user)` tylko gdy `$this->game->mode === GameMode::Ai && $this->game->status === GameStatus::InProgress`, a następnie odświeża stan (`$this->refreshGameState()`).
     - W `roll(AdvancePhaseAction $action, RunBotTurnAction $botTurnAction): void` — po `executeAdvancePhase(...)` wywołać `$this->runBotTurnIfNeeded($user, $botTurnAction);`.
     - W `mount(Game $game, RunBotTurnAction $botTurnAction): void` — po autoryzacji gracza, jeśli partia `ai` jest `InProgress` i aktualna tura należy do bota (np. po odświeżeniu strony), wywołać `$this->runBotTurnIfNeeded($user, $botTurnAction);` i zaktualizować `$this->currentPlayer`.

   *(Uwaga: `isPvpBoard = ! $isWaiting && $game->mode !== GameMode::Single;` już teraz obsługuje `GameMode::Ai`, więc pasek przeciwnika, modal podglądu stada bota, baner tury oraz modal końca gry z nazwą zwycięzcy zadziałają automatycznie.)*

## Wpływ na bazę danych i współbieżność

- **Nowa migracja:** **NIE.**
- **Współbieżność:** Cała mutacja tury bota jest realizowana wyłącznie przez `RunBotTurnAction` (`DB::transaction()` + `lockForUpdate()`). Komponent Livewire pozostaje cienką warstwą UI bez logiki zasad gry.

## Plan testów w PHPUnit (PostgreSQL `flock_and_roll_test`)

### Aktualizacja istniejących testów
1. `tests/Feature/LobbyTest.php`
   - Zaktualizować `test_lobby_modal_renders_all_modes_with_single_and_pvp_enabled()` (zmienić nazwę na adekwatną lub zaktualizować asercje):
     - `mode-ai` NIE posiada atrybutu `disabled`,
     - brak badge'a `Wkrótce`,
     - `mode-single` pozostaje `checked` i nie `disabled`,
     - `mode-pvp` pozostaje nie `disabled`,
     - brak dodatkowego przycisku tworzenia gry AI poza modalem „Nowa gra”.

2. `tests/Feature/Game/CreateGameTest.php`
   - Zastąpić `test_direct_http_request_with_ai_mode_is_rejected_with_422()` testem `test_authenticated_user_can_create_ai_game_via_post()`:
     - `POST games.store` z `mode=ai` przekierowuje na `games.show`,
     - `mode === GameMode::Ai`, `status === GameStatus::InProgress`, `phase === TurnPhase::Trade`, `turn_count === 1`, `current_seat === 1`,
     - `game_players`: miejsce `1` (`user_id === $user->id`, `is_ai === false`), miejsce `2` (`user_id === null`, `is_ai === true`),
     - `state` zawiera pełny bank minus 2 startowe króliki (`bank.rabbit === 58`, `herds[1].rabbit === 1`, `herds[2].rabbit === 1`).

### Nowe testy integracyjne pętli `gracz -> bot -> gracz`
3. `tests/Feature/Game/AiGameLoopTest.php`
   - `test_ai_board_renders_bot_opponent_card_without_polling()` (widoczny `opponent-card-2` z etykietą `Bot 2`, brak `wire:poll`)
   - `test_human_turn_automatically_triggers_bot_turn_and_returns_turn_to_human()` (Livewire `pages::games.show`: `skipTrade()` → `roll()` → tura wraca na `current_seat=1`, `phase=trade`, `turn_count=2`, `last_roll.seat === 2`, widoczny `last-roll-panel`)
   - `test_ai_game_ends_with_victory_modal_when_human_wins_without_bot_rolling()` (wymuszony rzut człowieka dający 5 gatunków → `status=finished`, człowiek `Win`, bot `Loss`, brak kolejnego rzutu bota, widoczny `victory-modal`)
   - `test_ai_game_ends_with_defeat_modal_when_bot_wins_on_auto_turn()` (wymuszona sekwencja rzutów: człowiek nie wygrywa, bot kompletuje 5 gatunków → `status=finished`, bot `Win`, człowiek `Loss`, widoczny `victory-modal` z `Bot 2`)
   - `test_reloading_ai_board_on_bot_turn_automatically_executes_bot_turn()` (`GET games.show` gdy `current_seat=2` automatycznie wykonuje turę bota i oddaje ruch graczowi)
   - `test_non_participant_gets_403_and_guest_redirects_to_login_on_ai_game()`

## Niejasności / Pytania przed startem

1. **Komunikat po wygranej bota:** W `show.blade.php` modal końca gry wyświetla `"Wygrał gracz: Bot 2"`. Czy taka etykieta jest OK na MVP M5-01, czy wolisz inną nazwę (np. `"Komputer"` lub `"Bot (Łatwy)"`)?

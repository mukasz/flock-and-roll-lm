# Plan 018: Start gry przez hosta i podstawowa pętla tur PvP (2–5 graczy)

- **Zadanie Linear:** [SUP-31](https://linear.app/superfarmer-lite-lm/issue/SUP-31/m4-03-start-gry-przez-hosta-i-podstawowa-petla-tur-pvp-2-5-graczy) (`M4-03: Start gry przez hosta i podstawowa pętla tur PvP (2–5 graczy)`)
- **Branch:** `sup-31`
- **Baza:** `master` (`f5b63fa`)

---

## Cel i zakres

Umożliwienie hostowi (`seat = 1`) rozpoczęcia partii PvP w poczekalni przy 2–5 graczach oraz rozegranie pełnej pętli tur w `PvpGameStrategy` (cykliczna kolejka, inkrementacja `turn_count` po zamknięciu rundy, koniec gry z wynikami `win`/`loss`) wraz z poprawnym przełączaniem `wire:poll.2s.visible` na planszy — polling działa w poczekalni i podczas tury innych graczy, a zatrzymuje się w trakcie własnej tury gracza.

> **Uwaga dot. zgodności z opisem w Linear (SUP-31):**
> - Repozytorium posiada już `app/Domain/Game/Strategies/PvpGameStrategy.php` (zarejestrowaną w `GameModeStrategyResolver`), dlatego **rozszerzamy istniejącą klasę** zamiast tworzyć duplikat `PvpStrategy.php`.
> - Przydzielanie startowego królika z banku dla każdego miejsca działa już wcześniej: host otrzymuje 1 królika w `PvpGameStrategy::initialState()` (`GameState::initial([1])`), a każdy dołączający gracz w `JoinGameAction` (`$state->addSeat($seat)`). `StartGameAction` **nie może** ponownie pobierać królika z banku (zapobiegnie to podwojeniu stad i naruszeniu puli banku).
> - Repozytorium używa **PHPUnit 12** (`TestCase`, `public function test_...(): void`), nie Pest.
> - Autoryzacja tury (`current_seat !== player->seat`) jest już wymuszana przez `AdvancePhaseAction::ensurePlayerTurn()`.

---

## Lista plików do utworzenia / modyfikacji

### 1. Nowe pliki

1. **`app/Domain/Game/Exceptions/CannotStartGameException.php`**
   - Dziedziczy po `\DomainException`.
   - Fabryki statyczne (spójne z `CannotJoinGameException`, `CannotAbandonGameException`):
     - `public static function forMode(GameMode $mode): self`
     - `public static function forStatus(GameStatus $status): self`
     - `public static function onlyHost(): self`
     - `public static function notEnoughPlayers(int $minPlayers = 2): self`
     - `public static function tooManyPlayers(int $maxPlayers = 5): self`

2. **`app/Domain/Game/Actions/StartGameAction.php`**
   - Stałe:
     - `public const int MIN_PLAYERS = 2;`
     - `public const int MAX_PLAYERS = 5;`
   - Sygnatura główna:
     - `public function execute(Game $game, User $user): void`
   - Logika wewnątrz `DB::transaction()` (stała kolejność sprawdzeń zgodnie z `game-concurrency-actions`):
     1. `$lockedGame = $this->lockGame($game->id);` (`Game::query()->whereKey($id)->lockForUpdate()->firstOrFail()`)
     2. `$player = $this->findAuthorizedPlayer($lockedGame, $user);` (brak → `AuthorizationException` / HTTP `403`)
     3. Walidacja trybu: `$lockedGame->mode === GameMode::Pvp` (inaczej `CannotStartGameException::forMode($lockedGame->mode)`)
     4. Walidacja statusu: `$lockedGame->status === GameStatus::Waiting` (inaczej `CannotStartGameException::forStatus($lockedGame->status)`)
     5. Walidacja hosta: `$player->seat === 1` (inaczej `CannotStartGameException::onlyHost()`)
     6. Pobranie aktywnych graczy (`$lockedGame->players()->whereNull('result')->orderBy('seat')->get()`).
     7. Walidacja liczby graczy: `count >= MIN_PLAYERS` (inaczej `notEnoughPlayers()`) oraz `count <= MAX_PLAYERS` (inaczej `tooManyPlayers()`).
     8. Hydracja `GameState::fromArray($lockedGame->state ?? [])` i weryfikacja, że każde aktywne miejsce istnieje w `state.seats` (defensywna kontrola spójności bez ponownego pobierania królika z banku).
     9. Dopisanie wpisu do `games.state['log']`:
        `['turn' => 1, 'seat' => 1, 'type' => 'start', 'summary' => "Gra rozpoczęta ({$count} graczy)."]`
     10. Aktualizacja `$lockedGame`:
         - `status => GameStatus::InProgress`
         - `current_seat => 1`
         - `phase => TurnPhase::Trade`
         - `turn_count => 1`
         - `state => $state->toArray()`

### 2. Modyfikowane pliki

3. **`app/Domain/Game/Strategies/PvpGameStrategy.php`**
   - `public function resolveVictory(Game $game, GamePlayer $player): bool`
     - Hydratuje `GameState::fromArray($game->state ?? [])`.
     - Jeśli `! $state->hasSeat($player->seat) || ! $state->hasWinningHerd($player->seat)`, zwraca `false`.
     - Dopisuje wpis `'win'` do `games.state['log']`:
       `['turn' => $game->turn_count, 'seat' => $player->seat, 'type' => 'win', 'summary' => "Tura {$game->turn_count} (Miejsce {$player->seat}): Zwycięstwo! Skompletowano całe stado."]`
     - Aktualizuje `$game` (`status => GameStatus::Finished`, `state => $state->toArray()`).
     - Aktualizuje zwycięskiego gracza (`$player->update(['result' => GameResult::Win])`).
     - Aktualizuje wszystkich pozostałych aktywnych graczy w tej partii:
       `$game->players()->where('id', '!=', $player->id)->whereNull('result')->update(['result' => GameResult::Loss->value]);`
     - Zwraca `true`.
   - `public function endTurn(Game $game, GamePlayer $player): void`
     - Pobiera posortowaną listę miejsc aktywnych graczy (`whereNull('result')->orderBy('seat')->pluck('seat')`).
     - Jeśli `$game->status !== GameStatus::InProgress || $activeSeats === []`, rzuca `CannotAdvancePhaseException::forStatus($game->status)`.
     - Wyznacza kolejne miejsce cyklicznie na podstawie `$game->current_seat`:
       - szuka pozycji `$currentSeat` w `$activeSeats` (`array_search`),
       - jeśli to ostatnie miejsce (albo nie znaleziono bieżącego), ustawia `$nextSeat = $activeSeats[0]` i `$nextTurnCount = $game->turn_count + 1`,
       - w przeciwnym razie `$nextSeat = $activeSeats[$currentIndex + 1]` i `$nextTurnCount = $game->turn_count`.
     - Aktualizuje `$game` (`current_seat => $nextSeat`, `phase => TurnPhase::Trade`, `turn_count => $nextTurnCount`).

4. **`routes/web.php`**
   - W grupie `middleware(['auth'])` dodać:
     ```php
     Route::post('games/{game:code}/start', [GameController::class, 'start'])->name('games.start');
     ```

5. **`app/Http/Controllers/GameController.php`**
   - Dodać metodę:
     ```php
     public function start(Request $request, Game $game, StartGameAction $action): RedirectResponse
     ```
     - Weryfikuje `$user instanceof User` (`abort_unless(..., 403)`).
     - Wywołuje `$action->execute($game, $user)`.
     - Łapie `CannotStartGameException` → `redirect()->route('games.show', $game)->with('error', $exception->getMessage())`.
     - W przypadku sukcesu → `redirect()->route('games.show', $game)`.

6. **`resources/views/pages/games/⚡show.blade.php`**
   - Dodać helper:
     ```php
     public function canStartGame(int $playerCount): bool
     {
         return $this->isHost()
             && $this->game->mode === GameMode::Pvp
             && $this->game->status === GameStatus::Waiting
             && $playerCount >= StartGameAction::MIN_PLAYERS
             && $playerCount <= StartGameAction::MAX_PLAYERS;
     }
     ```
   - Zaktualizować `shouldPoll(): bool`:
     ```php
     public function shouldPoll(): bool
     {
         if ($this->game->mode !== GameMode::Pvp || ! $this->game->status->isActive()) {
             return false;
         }

         return $this->game->status === GameStatus::Waiting
             || $this->game->current_seat !== $this->currentPlayer->seat;
     }
     ```
     (Dzięki temu `wire:poll.2s.visible` działa w poczekalni oraz podczas tury przeciwników, ale **nie działa** podczas własnej tury gracza ani po zakończeniu/porzuceniu gry.)
   - W panelu poczekalni (`@if ($this->isHost())`) zamienić na stałe wyłączony przycisk `start-pvp-game-button` na klasyczny formularz POST:
     ```blade
     <form method="POST" action="{{ route('games.start', $game) }}">
         @csrf
         <flux:button
             type="submit"
             variant="primary"
             :disabled="! $this->canStartGame($waitingPlayers->count())"
             data-test="start-pvp-game-button"
         >
             Rozpocznij grę
         </flux:button>
     </form>
     ```
   - Dostosować komunikat pomocniczy przy przycisku hosta (dla `< 2` graczy zachowuje `data-test="min-players-hint"` i tekst „Potrzeba co najmniej 2 graczy, aby rozpocząć grę.”; dla `≥ 2` graczy informuje, że można rozpocząć grę).
   - Poza własną turą przyciski akcji (`quick-trade-*`, `skip-trade-button`, `roll-dice-button`, `confirm-trade-button`) są już ukryte przez `@if ($this->canAct())`, a zamiast nich wyświetla się `waiting-for-turn-panel` („Oczekiwanie na ruch gracza na miejscu X.”).

---

## Wpływ na bazę danych i współbieżność

- **Migracje:** Nie są wymagane. Wszystkie potrzebne kolumny (`games.status`, `games.phase`, `games.turn_count`, `games.current_seat`, `games.state`, `game_players.seat`, `game_players.result`) istnieją.
- **Transakcyjność i blokady pesymistyczne:**
  - `StartGameAction::execute()` działa w `DB::transaction()` z `Game::query()->whereKey($game->id)->lockForUpdate()->firstOrFail()`, sprawdzając autoryzację, tryb, status, hosta i liczbę graczy dopiero **po** założeniu blokady. Chroni to przed race condition (np. jednoczesne dołączenie/wyjście gracza i kliknięcie „Rozpocznij grę”).
  - `AdvancePhaseAction::execute()` już wykonuje `DB::transaction()` + `lockForUpdate()`, dlatego `PvpGameStrategy::resolveVictory()` i `PvpGameStrategy::endTurn()` działają pod tą samą blokadą wiersza `games`.
- **Struktura `games.state` (`JSONB`):**
  - Brak zmian w schemacie JSONB.
  - `StartGameAction` dopisuje wyłącznie wpis `type: 'start'` do `games.state['log']`.
  - `PvpGameStrategy::resolveVictory()` dopisuje wpis `type: 'win'` do `games.state['log']`.
  - Liczba królików w banku pozostaje niezmieniona przy starcie (jest już poprawnie pomniejszona o 1 na każdego gracza przy tworzeniu pokoju i dołączaniu).

---

## Plan testów w PHPUnit (PostgreSQL `flock_and_roll_test`)

### 1. Testy jednostkowe — `tests/Unit/Domain/Game/PvpGameStrategyTest.php` (aktualizacja)
- `test_pvp_strategy_end_turn_cycles_through_three_active_players_and_increments_turn_after_full_round()` — `seat 1 → 2 → 3 → 1`, `turn_count` pozostaje `1` dla przejść `1→2` i `2→3`, rośnie do `2` po `3→1`, `phase` zawsze resetowana do `TurnPhase::Trade`.
- `test_pvp_strategy_end_turn_skips_inactive_players_with_result()` — jeśli gracz na miejscu `2` ma już `result`, przejście idzie `1 → 3 → 1`.
- `test_pvp_strategy_end_turn_throws_exception_for_waiting_game()` — bez zmian (zachować dla `Waiting`, ewentualnie `Finished`/`Abandoned`).
- `test_pvp_strategy_resolve_victory_returns_false_without_winning_herd()` — zastępuje stary stubowy test.
- `test_pvp_strategy_resolve_victory_finishes_game_with_win_and_losses_for_other_active_players()` — zwycięzca dostaje `GameResult::Win`, pozostali aktywni gracze `GameResult::Loss`, gracz z wcześniejszym wynikiem (np. opuścił grę) nie jest nadpisywany, `status = GameStatus::Finished`, dopisany wpis `'win'` w `log`.

### 2. Testy Feature — `tests/Feature/Game/StartGameTest.php` (nowy)
- `test_guest_cannot_start_game()` — redirect na `route('login')`, brak zmian w DB.
- `test_non_participant_cannot_start_game()` — `403 Forbidden`, status pozostaje `Waiting`.
- `test_host_can_start_pvp_game_with_two_players()` — status zmienia się na `InProgress`, `current_seat = 1`, `phase = Trade`, `turn_count = 1`, każdy gracz ma dokładnie `1` królika, bank ma `58` królików (nie `56`!), wpis `'start'` w `log`, redirect na `games.show`.
- `test_host_can_start_pvp_game_with_five_players()` — 5 graczy, bank ma `55` królików.
- `test_host_cannot_start_pvp_game_with_only_one_player()` — redirect z flash `error`, status pozostaje `Waiting`.
- `test_non_host_cannot_start_pvp_game()` — gracz na `seat = 2` dostaje redirect z flash `error`, status pozostaje `Waiting`.
- `test_cannot_start_game_in_non_waiting_statuses()` — `InProgress`, `Finished`, `Abandoned` zwracają błąd i nie resetują `turn_count` / `phase` / `current_seat` / `state`.
- `test_cannot_start_single_player_game()` — redirect z flash `error`, brak zmian w DB.
- `test_waiting_room_enables_start_button_for_host_with_at_least_two_players()` — asercja DOM/XPath, że `start-pvp-game-button` **nie ma** atrybutu `disabled` przy 2 graczach i ma `action` wskazujący na `route('games.start', $game)`.
- `test_waiting_room_disables_start_button_for_host_with_one_player()` — (już częściowo w `PvpWaitingRoomTest`, weryfikuje brak regresji).

### 3. Testy Feature — `tests/Feature/Game/PvpTurnLoopTest.php` (nowy)
- `test_three_player_pvp_turn_loop_advances_cyclically_and_increments_turn_count()` — pełna runda: gracz 1 (`skipTrade` + `roll`) → gracz 2 → gracz 3 → znów gracz 1 w turze 2.
- `test_player_cannot_trade_or_roll_out_of_turn()` — gracz na `seat = 2` podczas tury `seat = 1` dostaje flash `error`, brak zmian w `games.state`, `phase`, `current_seat`, `turn_count`.
- `test_polling_is_disabled_on_players_own_turn_and_enabled_when_waiting_for_others()` —
  - dla `seat = 1` (gdy `current_seat = 1`): brak `wire:poll.2s.visible`, widoczne kontrolki tury (`skip-trade-button` / `turn-action-panel`),
  - dla `seat = 2` (gdy `current_seat = 1`): obecne `wire:poll.2s.visible`, widoczny `waiting-for-turn-panel`, brak przycisków akcji (`skip-trade-button`, `roll-dice-button`, `confirm-trade-button`),
  - po zakończeniu gry (`Finished`): brak `wire:poll.2s.visible` dla żadnego z graczy.
- `test_pvp_game_finishes_with_win_and_loss_when_player_completes_herd_via_trade()` — gracz 1 wymienia zwierzęta kompletując 5 gatunków hodowlanych → `status = Finished`, gracz 1 ma `GameResult::Win`, gracze 2 i 3 mają `GameResult::Loss`.

### 4. Weryfikacja bramki CI
- `composer ci:check` (`pint --parallel --test`, `phpstan analyse`, `php artisan test`).

---

## Poza zakresem tego PR (do kolejnych zadań M4)

- Podgląd stad i statusów przeciwników na planszy PvP (`opponent-panel`).
- Dedykowany modal zwycięstwa / przegranej dla trybu PvP (obecny `victory-modal` jest wyłącznie dla `GameMode::Single`).
- Obsługa opuszczenia aktywnej partii PvP przez jednego z graczy (obecnie `PvpGameStrategy::abandon()` dla `InProgress` zamyka całą grę jako `Abandoned`).

---

## Niejasności / Pytania przed startem

1. **Modal końcowy w PvP:** Czy w ramach `SUP-31` wystarczy istniejący status `Zakończona` na pasku stanu (a modal zwycięstwa/przegranej i ekran wyników PvP trafią do kolejnego zadania M4), czy chcesz od razu prosty baner `Wygrałeś` / `Przegrałeś`? (Plan zakłada zostawienie modala na kolejne zadanie M4, żeby PR był mały i atomowy.)
2. **Wyjście/opuszczenie gry w trakcie partii PvP (`InProgress`):** Czy pozostawiamy obecne zachowanie `PvpGameStrategy::abandon()` (zamyka partię jako `Abandoned` dla obu graczy), a poprawkę dla 3–5 graczy zrobimy w osobnym zadaniu M4?

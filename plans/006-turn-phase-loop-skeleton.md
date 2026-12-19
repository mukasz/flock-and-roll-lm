# Plan 006: Szkielet pętli faz tury (trade -> roll -> nowa tura)

- **Zadanie Linear:** [SUP-16](https://linear.app/superfarmer-lite-lm/issue/SUP-16/m2-szkielet-petli-faz-tury-trade-roll-ze-stalym-rzutem-swiniaowca-nowa)
- **Branch:** `sup-16`

---

## Cel i zakres

Zbudowanie działającego szkieletu pętli rozgrywki dla trybu jednoosobowego (`single`) w oparciu o wzorce **State/Handler** (fazy tury) oraz **Strategy** (tryb gry), bez `if`/`switch` po `TurnPhase` i `GameMode` w akcji domenowej. Gracz przechodzi pełny cykl tury: ręcznie zatwierdza fazę wymiany (stub), wykonuje rzut (tymczasowo zawsze zwracający świnię i owcę w `state.last_roll` bez modyfikacji stada) i automatycznie przechodzi do kolejnej tury (`turn_count + 1`, `phase = trade`).

> **Uwaga dotycząca istniejącego kodu (różnice względem opisu w Linearze):**
> - **Enum fazy:** Repo już posiada `app/Domain/Game/Enums/TurnPhase.php` (`Trade = 'trade'`, `Roll = 'roll'`, `label(): string`). **Nie tworzymy** duplikatu `GamePhase`.
> - **Strategie trybu gry:** Repo już posiada `app/Domain/Game/Strategies/GameModeStrategy.php`, `SinglePlayerStrategy.php` oraz `GameModeStrategyResolver.php`. Rozszerzamy istniejące klasy zamiast tworzyć `Contracts/GameModeStrategy` czy `SingleModeStrategy`.
> - **Konwencja interfejsów:** Analogicznie do `GameModeStrategy` w `Strategies/`, interfejs `GamePhaseHandler` umieszczamy w `app/Domain/Game/Phases/`.
> - **Konwencja testów:** Repo używa testów klasowych PHPUnit (`extends TestCase` + `use RefreshDatabase;`) uruchamianych przez `composer ci:check` (`pint --parallel --test`, `phpstan analyse`, `php artisan test`).

---

## Lista plików do utworzenia / modyfikacji

1. **`app/Domain/Game/Strategies/GameModeStrategy.php`** *(modyfikacja)*
   - Dodanie metody do interfejsu:
     ```php
     /**
      * Finish the current turn and advance the game state according to mode rules.
      */
     public function endTurn(Game $game, GamePlayer $player): void;
     ```

2. **`app/Domain/Game/Strategies/SinglePlayerStrategy.php`** *(modyfikacja)*
   - Implementacja `endTurn(Game $game, GamePlayer $player): void`:
     ```php
     $game->update([
         'turn_count' => $game->turn_count + 1,
         'phase' => TurnPhase::Trade,
     ]);
     ```

3. **`app/Domain/Game/Exceptions/CannotAdvancePhaseException.php`** *(nowy)*
   - Wyjątek domenowy dziedziczący po `\DomainException` (analogicznie do `CannotAbandonGameException`), z fabrykami:
     - `public static function forStatus(GameStatus $status): self`
     - `public static function notPlayerTurn(): self`
     - `public static function playerAlreadyFinished(): self`

4. **`app/Domain/Game/Phases/GamePhaseHandler.php`** *(nowy)*
   - Interfejs handlera fazy tury:
     ```php
     interface GamePhaseHandler
     {
         /**
          * Handle advancing the game out of the current turn phase.
          *
          * @param  array<string, mixed>  $payload
          */
         public function handle(Game $game, GamePlayer $player, array $payload = []): void;
     }
     ```

5. **`app/Domain/Game/Phases/TradePhaseHandler.php`** *(nowy)*
   - Implementacja `GamePhaseHandler` (stub):
     - Ignoruje ewentualny `$payload` wymian.
     - Przestawia fazę gry na rzut: `$game->update(['phase' => TurnPhase::Roll])`.

6. **`app/Domain/Game/Phases/RollPhaseHandler.php`** *(nowy)*
   - Implementacja `GamePhaseHandler` (stub):
     - Zależność wstrzykiwana w konstruktorze: `private readonly GameModeStrategyResolver $strategyResolver`.
     - Pobiera bieżący `$state = $game->state ?? []`, ustawia:
       ```php
       $state['last_roll'] = [
           'green' => 'sheep',
           'red' => 'pig',
           'seat' => $player->seat,
           'turn' => $game->turn_count,
       ];
       ```
       i zapisuje `$game->update(['state' => $state])` (bez silnika rozmnażania i bez modyfikacji stada gracza). Pole `seat` i `turn` zabezpiecza przyszły tryb PvP/AI przed niejednoznacznym „ostatnim rzutem”.
     - Rozwiązuje strategię przez `$this->strategyResolver->resolve($game->mode)` i wywołuje `$strategy->endTurn($game, $player)`.
     - *Uwaga architektoniczna pod przyszły silnik gry:* po dodaniu warunku zwycięstwa należy rozstrzygnąć wygraną **przed** wywołaniem `endTurn()` (np. osobna metoda `finishGame($game, $winner)` w strategii), tak aby `endTurn()` odpowiadało wyłącznie za rotację tury (`current_seat` / `turn_count`).

7. **`app/Domain/Game/Phases/GamePhaseResolver.php`** *(nowy)*
   - Zależności wstrzykiwane w konstruktorze: `TradePhaseHandler $tradePhaseHandler`, `RollPhaseHandler $rollPhaseHandler` (albo rozwiązywanie z kontenera / konstruktora — spójne z `GameModeStrategyResolver`).
   - Metoda publiczna mapująca `TurnPhase` przez `match`:
     ```php
     public function resolve(TurnPhase $phase): GamePhaseHandler
     {
         return match ($phase) {
             TurnPhase::Trade => $this->tradePhaseHandler,
             TurnPhase::Roll => $this->rollPhaseHandler,
         };
     }
     ```

8. **`app/Domain/Game/Actions/AdvancePhaseAction.php`** *(nowy)*
   - Zależność wstrzykiwana w konstruktorze: `private readonly GamePhaseResolver $phaseResolver`.
   - Metoda publiczna:
     ```php
     /**
      * Advance the current turn phase for the active participant inside a transaction.
      *
      * @param  array<string, mixed>  $payload
      *
      * @throws AuthorizationException
      * @throws CannotAdvancePhaseException
      */
     public function execute(Game $game, User $user, array $payload = []): void
     ```
   - Przebieg wewnątrz `DB::transaction()` (małe metody prywatne, jak w `AbandonGameAction`):
     1. `lockGame(int $gameId): Game` — `Game::query()->whereKey($gameId)->lockForUpdate()->firstOrFail()`.
     2. `findAuthorizedPlayer(Game $game, User $user): GamePlayer` — jeśli brak rekordu w `$game->players()`, rzuca `AuthorizationException('Nie jesteś uczestnikiem tej gry.')`.
     3. `ensureInProgress(Game $game): void` — jeśli `$game->status !== GameStatus::InProgress`, rzuca `CannotAdvancePhaseException::forStatus($game->status)`.
     4. `ensurePlayerActive(GamePlayer $player): void` — jeśli `$player->result !== null`, rzuca `CannotAdvancePhaseException::playerAlreadyFinished()` (zabezpieczenie pod PvP 3+, gdzie gracz po porzuceniu partii nadal istnieje w `game_players`).
     5. `ensurePlayerTurn(Game $game, GamePlayer $player): void` — jeśli `$game->current_seat !== $player->seat`, rzuca `CannotAdvancePhaseException::notPlayerTurn()`.
     6. Delegacja: `$this->phaseResolver->resolve($lockedGame->phase)->handle($lockedGame, $player, $payload)`.

9. **`app/Http/Controllers/GameController.php`** *(modyfikacja)*
   - Dodanie metody:
     ```php
     public function action(Request $request, Game $game, AdvancePhaseAction $action): RedirectResponse
     ```
   - Weryfikuje `$user = $request->user(); abort_unless($user instanceof User, 403);`.
   - Na etapie stuba przekazuje pustą tablicę `[]` do `$action->execute($game, $user, [])` (bez przekazywania surowego `$request->except(['_token'])`). Przy dodaniu właściwych wymian należy wprowadzić walidację/DTO per faza, aby uniknąć `if`-ozy na surowym payloadzie w kontrolerze.
   - W przypadku `CannotAdvancePhaseException` przekierowuje na `route('games.show', $game)` z `with('error', $exception->getMessage())`.
   - Po sukcesie przekierowuje na `route('games.show', $game)`.

10. **`routes/web.php`** *(modyfikacja)*
    - W grupie `Route::middleware(['auth'])`:
      ```php
      Route::post('games/{game:code}/action', [GameController::class, 'action'])->name('games.action');
      ```

11. **`resources/views/pages/games/⚡show.blade.php`** *(modyfikacja)*
    - W `mount(Game $game)` zapisujemy również `$this->currentPlayer` (rekord `GamePlayer` zalogowanego użytkownika — nadal zwracając `403`, jeśli nie istnieje).
    - Dodanie cienkich metod pomocniczych UI (bez logiki domenowej):
      - `canAct(): bool` — sprawdza jednocześnie:
        - `$this->game->status === GameStatus::InProgress`
        - `$this->currentPlayer->result === null`
        - `$this->game->current_seat === $this->currentPlayer->seat`
        *(W trybie `single` zawsze prawdziwe dla aktywnej gry; w przyszłym PvP/AI automatycznie ukrywa/blokuje przyciski akcji dla graczy czekających na swoją turę lub po porzuceniu partii.)*
      - `lastRoll(): ?array` (odczyt `$this->game->state['last_roll'] ?? null`)
      - pomocnicze mapowanie nazw zwierząt ze stuba (`'sheep' => 'Owca'`, `'pig' => 'Świnia'`) w metodzie prezentacyjnej (do czasu powstania enuma `Animal`).
    - Wyświetlanie w widoku (gdy `$this->canAct()`):
      - w fazie `TurnPhase::Trade`: komunikat, że wymiany nie są jeszcze dostępne, oraz formularz `POST` (`route('games.action', $game)`, `@csrf`) z przyciskiem **„Zatwierdź wymianę”** (`data-test="confirm-trade-button"`).
      - w fazie `TurnPhase::Roll`: formularz `POST` (`route('games.action', $game)`, `@csrf`) z przyciskiem **„Rzuć kośćmi”** (`data-test="roll-dice-button"`).
    - Gdy gra jest `InProgress`, ale `! $this->canAct()`, widok wyświetla czytelny komunikat oczekiwania na ruch innego gracza (lub brak akcji dla gracza z `result !== null`), bez formularza.
    - Wyświetlanie ostatniego rzutu (`state.last_roll`) — jeśli nie jest `null`, czytelna karta pokazująca wylosowane kości: zielona = **Owca**, czerwona = **Świnia**, wraz z numerem tury / miejsca (`data-test="last-roll-panel"`).
    - Brak wymogu posiadania zwierząt przez gracza i brak `state.log` w tym etapie.

12. **Testy** *(nowe pliki)*
    - `tests/Feature/Game/TurnLoopTest.php`
    - `tests/Unit/Domain/Game/GamePhaseResolverTest.php`

---

## Wpływ na bazę danych i współbieżność

- **Migracje:** Brak nowej migracji — kolumny `games.turn_count`, `games.current_seat`, `games.phase`, `games.status`, `games.state` (`JSONB`) oraz `game_players.seat` już istnieją.
- **Transakcyjność i blokady:** `AdvancePhaseAction::execute()` wykonuje odczyt, walidację uczestnictwa / statusu / `current_seat` oraz mutację (w handlerze i strategii) wewnątrz jednej transakcji `DB::transaction()` z blokadą pesymistyczną `Game::query()->whereKey($gameId)->lockForUpdate()->firstOrFail()`.
- **Struktura `games.state` (`JSONB`):**
  - Przed pierwszym rzutem: `['last_roll' => null]`.
  - Po rzucie w `RollPhaseHandler`: `['last_roll' => ['green' => 'sheep', 'red' => 'pig', 'seat' => 1, 'turn' => 1]]` (wartości `seat` i `turn` pobierane z `$player->seat` i `$game->turn_count`).
  - Nie dodajemy jeszcze `state.log` ani pól stada/banku.

---

## Plan testów (Checklist przypadków brzegowych)

### `tests/Feature/Game/TurnLoopTest.php`
- `test_single_player_completes_full_turn_loop_and_advances_turn_count`:
  - Start: `status = InProgress`, `phase = Trade`, `turn_count = 1`, `state = ['last_roll' => null]`.
  - `POST /games/{code}/action` (w fazie `Trade`, również z nadmiarowym payloadem) → redirect na `games.show`, `phase = Roll`, `turn_count = 1`, `state['last_roll'] = null`.
  - `POST /games/{code}/action` (w fazie `Roll`) → redirect na `games.show`, `phase = Trade`, `turn_count = 2`, `state['last_roll'] = ['green' => 'sheep', 'red' => 'pig', 'seat' => 1, 'turn' => 1]`.
- `test_non_participant_is_forbidden_from_advancing_phase`:
  - Użytkownik spoza `game_players` dostaje `403 Forbidden`, stan gry pozostaje bez zmian.
- `test_guest_is_redirected_to_login_when_advancing_phase`:
  - Niezalogowany użytkownik dostaje przekierowanie do `route('login')`.
- `test_cannot_advance_phase_for_finished_abandoned_or_waiting_game`:
  - Dla statusów `Finished`, `Abandoned`, `Waiting` żądanie nie zmienia `phase`, `turn_count` ani `state['last_roll']`, przekierowuje na `games.show` z `session('error')`.
- `test_cannot_advance_phase_when_it_is_not_players_turn`:
  - Gdy `games.current_seat !== player.seat`, żądanie nie zmienia stanu gry i przekierowuje z `session('error')`.
- `test_cannot_advance_phase_when_player_already_has_result`:
  - Gdy `game_players.result !== null` (np. `Loss` po porzuceniu w przyszłym PvP 3+), żądanie nie zmienia stanu gry i przekierowuje z `session('error')`.
- `test_board_renders_trade_button_in_trade_phase_and_roll_button_in_roll_phase`:
  - W fazie `Trade` widoczny jest `confirm-trade-button` i brak `roll-dice-button`.
  - W fazie `Roll` widoczny jest `roll-dice-button` i brak `confirm-trade-button`.
  - Po rzucie widok pokazuje sekcję `last-roll-panel` z etykietami `Owca` i `Świnia` oraz kontekstem tury/miejsca.
- `test_board_hides_turn_action_buttons_when_not_players_turn_or_inactive_game`:
  - Dla gry `Finished`/`Abandoned` oraz dla aktywnej gry z `current_seat !== player.seat` (lub `player.result !== null`) nie renderują się przyciski `confirm-trade-button` ani `roll-dice-button`.

### `tests/Unit/Domain/Game/GamePhaseResolverTest.php`
- `test_resolver_returns_trade_phase_handler_for_trade_phase`.
- `test_resolver_returns_roll_phase_handler_for_roll_phase`.
- `test_single_player_end_turn_increments_turn_count_and_resets_phase_to_trade`.

### Weryfikacja końcowa
- Uruchomienie `composer ci:check` (`pint --parallel --test`, `phpstan analyse`, `php artisan test`).

---

## Niejasności / Pytania przed startem

- **Brak blokujących pytań.** Jedyna istotna decyzja to potwierdzenie, że zgodnie z istniejącym kodem reużywamy `TurnPhase`, `GameModeStrategy` i `SinglePlayerStrategy` (zamiast tworzyć duplikaty `GamePhase` / `SingleModeStrategy` z treści zgłoszenia w Linearze).

# Plan 005: Opuszczenie gry (AbandonGameAction + Strategia trybu gry + modal Flux UI)

- **Zadanie Linear:** [SUP-15](https://linear.app/superfarmer-lite-lm/issue/SUP-15/m2-opuszczenie-gry-abandongameaction-strategia-trybu-gry-modal-flux-ui)
- **Branch:** `sup-15`

---

## Cel i zakres

Umożliwienie uczestnikowi bezpiecznego opuszczenia aktywnej partii (`in_progress` lub `waiting`) z poziomu widoku planszy (`/games/{code}`) za pomocą zwykłego żądania `POST` i modala potwierdzenia Flux UI. Logika zależna od trybu gry (`single`, `ai`, `pvp`) zostaje zamknięta w istniejącej warstwie strategii (`GameModeStrategy` / `SinglePlayerStrategy` / `GameModeStrategyResolver`), bez `if`/`switch` po `GameMode` w akcji domenowej.

> **Uwaga dotycząca istniejącego kodu:** Warstwa strategii (`app/Domain/Game/Strategies/GameModeStrategy.php`, `SinglePlayerStrategy.php`, `GameModeStrategyResolver.php`) oraz wyjątek `UnsupportedGameModeException` zostały już utworzone w ramach `004-create-game-modal-and-start.md` (`SUP-14`). W tym zadaniu rozszerzamy istniejące klasy zamiast tworzyć duplikaty (`Contracts/GameModeStrategy` czy `SingleModeStrategy`).

---

## Lista plików do utworzenia / modyfikacji

1. **`app/Domain/Game/Strategies/GameModeStrategy.php`** *(modyfikacja)*
   - Dodanie metody do interfejsu:
     ```php
     public function abandon(Game $game, GamePlayer $player): void;
     ```

2. **`app/Domain/Game/Strategies/SinglePlayerStrategy.php`** *(modyfikacja)*
   - Implementacja `abandon(Game $game, GamePlayer $player): void`:
     - aktualizacja statusu gry: `$game->update(['status' => GameStatus::Abandoned])`,
     - aktualizacja wyniku gracza: `$player->update(['result' => GameResult::Loss])`.

3. **`app/Domain/Game/Exceptions/CannotAbandonGameException.php`** *(nowy)*
   - Wyjątek domenowy dziedziczący po `\DomainException` rzucany przy próbie opuszczenia gry o statusie innym niż `GameStatus::InProgress` lub `GameStatus::Waiting` (np. `Finished`, `Abandoned`), z fabryką `public static function forStatus(GameStatus $status): self`.

4. **`app/Domain/Game/Actions/AbandonGameAction.php`** *(nowy)*
   - Zależność wstrzykiwana w konstruktorze: `private readonly GameModeStrategyResolver $strategyResolver`.
   - Metoda publiczna:
     ```php
     public function execute(Game $game, User $user): void
     ```
   - Przebieg wewnątrz `DB::transaction()`:
     - Pobranie i zablokowanie rekordu gry: `Game::query()->whereKey($game->id)->lockForUpdate()->firstOrFail()`.
     - Wyszukanie uczestnika: `$player = $lockedGame->players()->where('user_id', $user->id)->first()`.
     - Jeśli `$player === null` → rzucenie `Illuminate\Auth\Access\AuthorizationException` (HTTP 403).
     - Sprawdzenie statusu gry (`in_array($lockedGame->status, [GameStatus::InProgress, GameStatus::Waiting], true)`). Jeśli nie → rzucenie `CannotAbandonGameException::forStatus($lockedGame->status)`.
     - Rozwiązanie strategii przez `$this->strategyResolver->resolve($lockedGame->mode)` i wywołanie `$strategy->abandon($lockedGame, $player)`.

5. **`app/Http/Controllers/GameController.php`** *(modyfikacja)*
   - Dodanie metody:
     ```php
     public function abandon(Request $request, Game $game, AbandonGameAction $action): RedirectResponse
     ```
   - Waliduje obecność zalogowanego `User` (`abort_unless($user instanceof User, 403)`).
   - Wywołuje `$action->execute($game, $user)`:
     - w przypadku `CannotAbandonGameException` przekierowuje do `route('games.show', $game)` z komunikatem błędu (`with('error', $exception->getMessage())`) bez zmiany stanu w bazie,
     - po sukcesie przekierowuje do `route('lobby')` z komunikatem flash (`with('status', 'Gra została opuszczona.')`).

6. **`routes/web.php`** *(modyfikacja)*
   - W grupie `Route::middleware(['auth'])` dodanie trasy:
     ```php
     Route::post('games/{game:code}/abandon', [GameController::class, 'abandon'])->name('games.abandon');
     ```

7. **`resources/views/pages/games/⚡show.blade.php`** *(modyfikacja)*
   - W prawym górnym rogu nagłówka (obok badge statusu) dodanie przycisku `<flux:modal.trigger name="abandon-game">` z `<flux:button variant="danger" size="sm" data-test="open-abandon-game-modal">Opuść grę</flux:button>` (renderowanego, gdy gra ma status `InProgress` lub `Waiting`).
   - Dodanie `<flux:modal name="abandon-game" class="max-w-md">` z pytaniem o potwierdzenie opuszczenia partii oraz formularzem:
     - `method="POST"` `action="{{ route('games.abandon', $game) }}"` z `@csrf`,
     - przyciskiem anulowania zamykającym modal oraz przyciskiem submit (`data-test="confirm-abandon-game-button"`).
   - Wyświetlenie ewentualnego komunikatu flash `session('error')`.

8. **`resources/views/pages/⚡lobby.blade.php`** *(modyfikacja)*
   - Wyświetlenie komunikatu flash `session('status')` (np. po opuszczeniu gry i przekierowaniu do `/lobby`).

9. **Testy Pest** *(nowe pliki)*
   - `tests/Feature/Game/AbandonGameTest.php`
   - `tests/Unit/Domain/Game/SinglePlayerStrategyTest.php` *(opcjonalnie lub w ramach `AbandonGameTest.php` — zalecane wydzielenie unit testów strategii i resolvera)*

---

## Wpływ na bazę danych i współbieżność

- **Migracje:** Brak nowej migracji — kolumny `games.status` (enum z wartością `abandoned`) oraz `game_players.result` (enum z wartością `loss`) już istnieją.
- **Transakcyjność i blokady:** `AbandonGameAction::execute()` wykonuje cały odczyt stanu, weryfikację uczestnictwa/statusu oraz mutację wewnątrz `DB::transaction()` z pesymistyczną blokadą `Game::query()->whereKey($game->id)->lockForUpdate()->firstOrFail()`, co eliminuje wyścigi (np. równoczesne opuszczenie gry i zakończenie tury).
- **Struktura `games.state` (`JSONB`):** Bez zmian w tym PR (`last_roll` pozostaje bez zmian).

---

## Plan testów w Pest (Checklist przypadków brzegowych)

### `tests/Feature/Game/AbandonGameTest.php`
- `it('allows an active single-player participant to abandon the game and redirects to lobby')`:
  - `POST /games/{code}/abandon` dla gry `Single` w statusie `InProgress` ustawia `games.status = GameStatus::Abandoned` oraz `game_players.result = GameResult::Loss`, przekierowuje na `route('lobby')` z `session('status')`.
- `it('allows abandoning a waiting game')`:
  - Gra w statusie `Waiting` może zostać opuszczona przez uczestnika ze skutkiem `Abandoned` + `Loss`.
- `it('forbids a non-participant from abandoning the game with 403')`:
  - Użytkownik spoza `game_players` dostaje `403 Forbidden`, a status gry i wyniki graczy pozostają niezmienione.
- `it('redirects guest to login when attempting to abandon a game')`:
  - Niezalogowany użytkownik dostaje przekierowanie do `route('login')`, bez zmiany stanu w DB.
- `it('refuses to abandon an already finished or abandoned game without overwriting result')`:
  - Dla gry `Finished` (np. `result = Win`) lub `Abandoned` (np. `result = Loss`) żądanie nie zmienia `games.status` ani `game_players.result` i przekierowuje z komunikatem błędu.
- `it('renders abandon game button and confirmation modal on active game board')`:
  - `GET /games/{code}` dla aktywnej gry zawiera przycisk „Opuść grę” oraz formularz `POST` wskazujący na `route('games.abandon', $game)`.
- `it('hides abandon game button on finished or abandoned game board')`:
  - `GET /games/{code}` dla gry zakończonej/porzuconej nie renderuje przycisku opuszczenia gry.

### `tests/Unit/Domain/Game/SinglePlayerStrategyTest.php`
- `it('marks single-player game as abandoned and player result as loss')`:
  - Bezpośredni test `SinglePlayerStrategy::abandon($game, $player)` weryfikujący `GameStatus::Abandoned` i `GameResult::Loss`.
- `it('resolves SinglePlayerStrategy for single mode and throws UnsupportedGameModeException for ai and pvp')`:
  - Weryfikacja `GameModeStrategyResolver::resolve()` dla `GameMode::Single`, `GameMode::Ai` i `GameMode::Pvp`.

# Plan 004: Modal tworzenia gry z wyborem trybu i start partii `in_progress`

- **Zadanie Linear:** [SUP-17](https://linear.app/superfarmer-lite-lm/issue/SUP-17/m2-modal-tworzenia-gry-z-wyborem-trybu-single-aktywny-aipvp)
- **Nazwa brancha:** `sup-17`
- **Atomowość PR:** Jedno spójne pionowe cięcie (migracja kolumn rozgrywki, strategia trybu `GameModeStrategyResolver`, aktualizacja `CreateGameAction`, endpoint `POST /games` z walidacją, modal w `/lobby` oraz minimalny widok `/games/{code}` w Livewire SFC + testy). *(Uwaga: repozytorium używa `phpunit/phpunit` z `Tests\TestCase` i `RefreshDatabase` na bazie PostgreSQL `flock_and_roll_test`.)*

---

## Cel i zakres

Rozbudowa modala tworzenia gry w `/lobby` o wybór trybu (`single` aktywny i domyślnie zaznaczony, `ai` i `pvp` zablokowane z etykietą „Wkrótce”) wysyłanego klasycznym żądaniem `POST /games`. Zastąpienie stuba w `CreateGameAction` (z użyciem `GameModeStrategyResolver`), aby nowa partia startowała ze statusem `in_progress`, fazą `trade`, turą `1` i przekierowywała gracza bezpośrednio na minimalny widok planszy `/games/{code}` (Livewire SFC z autoryzacją uczestnika).

---

## Lista plików do utworzenia / modyfikacji

### 1. Baza danych i modele

1. **`database/migrations/2026_12_18_000001_add_gameplay_columns_to_games_and_players.php`** *(nowy)*
   - Tabela `games`:
     - `phase`: `string('phase')->default('trade')`
     - `turn_count`: `unsignedInteger('turn_count')->default(1)`
     - `current_seat`: `smallInteger('current_seat')->default(1)`
     - `state`: `jsonb('state')->nullable()`
   - Tabela `game_players`:
     - `is_ai`: `boolean('is_ai')->default(false)`
   - `down()` usuwa dodane kolumny z obu tabel.

2. **`app/Domain/Game/Enums/TurnPhase.php`** *(nowy)*
   - Backed enum `enum TurnPhase: string`:
     - `case Trade = 'trade';`
     - `case Roll = 'roll';`
   - Metoda `public function label(): string` (`Trade` → `'Wymiana'`, `Roll` → `'Rzut kostkami'`).

3. **`app/Models/Game.php`** *(modyfikacja)*
   - Rozszerzenie `#[Fillable]` o `'phase'`, `'turn_count'`, `'current_seat'`, `'state'`.
   - Rozszerzenie `casts()`:
     - `'phase' => TurnPhase::class`
     - `'turn_count' => 'integer'`
     - `'current_seat' => 'integer'`
     - `'state' => 'array'`
   - Aktualizacja adnotacji `@property` w PHPDoc.

4. **`app/Models/GamePlayer.php`** *(modyfikacja)*
   - Rozszerzenie `#[Fillable]` o `'is_ai'`.
   - Rozszerzenie `casts()` o `'is_ai' => 'boolean'`.
   - Aktualizacja adnotacji `@property` w PHPDoc.

5. **`database/factories/GameFactory.php` i `database/factories/GamePlayerFactory.php`** *(modyfikacja)*
   - Uzupełnienie domyślnych wartości: `phase => TurnPhase::Trade`, `turn_count => 1`, `current_seat => 1`, `state => ['last_roll' => null]` w `GameFactory` oraz `is_ai => false` w `GamePlayerFactory`.

---

### 2. Logika domenowa (`app/Domain/Game/`)

6. **`app/Domain/Game/Exceptions/UnsupportedGameModeException.php`** *(nowy)*
   - Dziedziczy po `\DomainException`.
   - Konstruktor / statyczna metoda `public static function forMode(GameMode $mode): self`.

7. **`app/Domain/Game/Strategies/GameModeStrategy.php`** *(nowy)*
   - Interfejs strategii trybu gry:
     - `public function mode(): GameMode;`
     - `public function initialStatus(): GameStatus;`
     - `public function initialState(): array;` (`@return array<string, mixed>`)
     - `public function createPlayers(Game $game, User $creator): void;`

8. **`app/Domain/Game/Strategies/SinglePlayerStrategy.php`** *(nowy)*
   - Implementuje `GameModeStrategy`:
     - `mode()` → `GameMode::Single`
     - `initialStatus()` → `GameStatus::InProgress`
     - `initialState()` → `['last_roll' => null]`
     - `createPlayers(Game $game, User $creator): void` → tworzy rekord `game_players` (`user_id => $creator->id`, `seat => 1`, `is_ai => false`, `result => null`).

9. **`app/Domain/Game/Strategies/GameModeStrategyResolver.php`** *(nowy)*
   - Przechowuje mapę obsługiwanych strategii (indeksowaną po `$strategy->mode()->value`, bez `if`/`switch` po `GameMode`).
   - Domyślnie rejestruje `SinglePlayerStrategy` (np. przez konstruktor z listą strategii / kontener).
   - `public function resolve(GameMode $mode): GameModeStrategy` — zwraca strategię lub rzuca `UnsupportedGameModeException::forMode($mode)`.

10. **`app/Domain/Game/Actions/CreateGameAction.php`** *(modyfikacja)*
    - Wstrzyknięcie `GameModeStrategyResolver` przez konstruktor.
    - Zmiana sygnatury: `public function execute(User $user, GameMode $mode = GameMode::Single): Game`.
    - Rozwiązuje strategię przed transakcją (`$strategy = $this->strategyResolver->resolve($mode)`).
    - Wewnątrz `DB::transaction()` (z retry dla kolizji `code`):
      - Tworzy `Game` z `code`, `mode => $mode`, `status => $strategy->initialStatus()`, `phase => TurnPhase::Trade`, `turn_count => 1`, `current_seat => 1`, `state => $strategy->initialState()`.
      - Wywołuje `$strategy->createPlayers($game, $user)`.

---

### 3. HTTP, walidacja i routing

11. **`app/Http/Requests/StoreGameRequest.php`** *(nowy)*
    - `public function authorize(): bool` — zwraca `$this->user() !== null`.
    - `public function rules(): array` — `'mode' => ['required', 'string', Rule::in([GameMode::Single->value])]`.
    - `public function gameMode(): GameMode` — zwraca `GameMode::from($this->string('mode')->toString())`.

12. **`app/Http/Controllers/GameController.php`** *(nowy)*
    - `public function store(StoreGameRequest $request, CreateGameAction $action): RedirectResponse`
    - Tworzy grę przez `$action->execute($request->user(), $request->gameMode())` i zwraca `redirect()->route('games.show', $game)`.

13. **`routes/web.php`** *(modyfikacja)*
    - W grupie `Route::middleware(['auth'])`:
      - `Route::post('games', [GameController::class, 'store'])->name('games.store');`
      - `Route::livewire('games/{game:code}', 'pages::games.show')->name('games.show');`

---

### 4. Widoki (`resources/views/`)

14. **`resources/views/pages/⚡lobby.blade.php`** *(modyfikacja)*
    - Usunięcie metody `createGame()` z klasy komponentu Livewire.
    - W `<flux:modal name="create-game">`:
      - Klasyczny formularz `<form method="POST" action="{{ route('games.store') }}" class="space-y-6">` z `@csrf`.
      - Wybór trybu (`name="mode"`):
        - `single` (`Gra solo`) — aktywne radio/karta, `checked`, opis „Rozgrywka jednoosobowa przeciwko bankowi”.
        - `ai` (`Z komputerem`) — `disabled`, `<flux:badge size="sm">Wkrótce</flux:badge>`.
        - `pvp` (`Z innym graczem`) — `disabled`, `<flux:badge size="sm">Wkrótce</flux:badge>`.
      - Przycisk `type="submit"` („Rozpocznij grę”).

15. **`resources/views/pages/games/⚡show.blade.php`** *(nowy Livewire SFC)*
    - Właściwość `public Game $game;`.
    - `public function mount(Game $game): void`:
      - Sprawdza, czy zalogowany użytkownik jest uczestnikiem partii (`$game->players()->where('user_id', Auth::id())->exists()`), w przeciwnym razie `abort(403)`.
      - Ustawia `$this->game = $game;`.
    - Minimalny widok planszy wyświetlający:
      - Kod gry (`{{ $game->code }}`)
      - Tryb (`{{ $game->mode->label() }}`)
      - Status (`{{ $game->status->label() }}`)
      - Numer tury (`{{ $game->turn_count }}`)
      - Aktualną fazę (`{{ $game->phase->label() }}`)

---

## Wpływ na bazę danych i współbieżność

- **Nowa migracja:** Tak (`2026_12_18_000001_add_gameplay_columns_to_games_and_players.php`) — dodaje `phase`, `turn_count`, `current_seat`, `state` (`jsonb`) do `games` oraz `is_ai` do `game_players`.
- **Transakcyjność:** Tworzenie rekordów `games` i `game_players` w `CreateGameAction::execute()` odbywa się atomowo wewnątrz `DB::transaction()` z obsługą ponowienia przy kolizji unikalnego `code`. `lockForUpdate()` nie jest wymagane przy `INSERT` nowej gry (zostanie użyte w kolejnych zadaniach mutujących istniejącą grę).
- **Struktura `games.state` (`JSONB`):** Minimalny stan startowy `['last_roll' => null]` (gotowy do rozszerzenia o pulę banku, stada graczy i `log` w kolejnych zadaniach M2).

---

## Plan testów (Checklist przypadków brzegowych)

### `tests/Feature/Game/CreateGameTest.php` *(nowy)*
- [ ] `test_authenticated_user_can_create_single_player_game_via_post`: `POST /games` z `mode=single` tworzy rekord `games` (`status = in_progress`, `phase = trade`, `turn_count = 1`, `current_seat = 1`, `state = ['last_roll' => null]`), rekord `game_players` (`seat = 1`, `is_ai = false`, `result = null`) oraz przekierowuje na `/games/{code}`.
- [ ] `test_direct_http_request_with_ai_or_pvp_mode_is_rejected_with_422`: `postJson('/games', ['mode' => 'ai'])` oraz `postJson('/games', ['mode' => 'pvp'])` zwracają status `422` i nie tworzą rekordu w bazie.
- [ ] `test_missing_or_invalid_mode_is_rejected_with_422`: brak pola `mode` lub nieznana wartość zwraca `422`.
- [ ] `test_guest_cannot_create_game`: niezalogowany użytkownik przy `POST /games` jest przekierowywany na `/login` i nie tworzy gry.
- [ ] `test_game_mode_strategy_resolver_throws_for_unsupported_modes`: `GameModeStrategyResolver` zwraca `SinglePlayerStrategy` dla `GameMode::Single` oraz rzuca `UnsupportedGameModeException` dla `GameMode::Ai` i `GameMode::Pvp`.
- [ ] `test_participant_can_view_game_page_and_non_participant_gets_403`: uczestnik gry widzi `/games/{code}` (kod gry, tryb, turę `1`, fazę `Wymiana`), inny zalogowany użytkownik dostaje `403`, a niezalogowany przekierowanie na `/login`.

### `tests/Feature/LobbyTest.php` *(modyfikacja)*
- [ ] `test_lobby_modal_renders_all_modes_with_only_single_enabled`: widok `/lobby` renderuje opcje `single` (aktywna, domyślnie zaznaczona), `ai` i `pvp` (z atrybutem `disabled` i etykietą „Wkrótce”) oraz formularz `POST /games`.
- [ ] Aktualizacja istniejących asercji w `LobbyTest.php`, które dotychczas sprawdzały stary stub `createGame` (`GameStatus::Abandoned`, `GameResult::Loss`) — zastąpienie testem wywołania `POST /games` z `mode=single` (lub testem `CreateGameAction` z `GameStatus::InProgress` i `result = null`).

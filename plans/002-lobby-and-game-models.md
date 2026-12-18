# Plan 002: Utworzenie strony Lobby (`/lobby`) oraz modeli `Game` i `GamePlayer` (vertical slice)

- **Zadanie Linear:** [SUP-8](https://linear.app/superfarmer-lite-lm/issue/SUP-8/utworzenie-strony-lobby-lobby-oraz-modeli-game-i-gameplayer-vertical)
- **Nazwa brancha:** `sup-8`
- **Atomowość PR:** Zadanie stanowi spójne pionowe cięcie (vertical slice) — ~12 małych plików produkcyjnych (3 enumy, 2 migracje, 2 modele + rozszerzenie `User`, 2 fabryki, 1 akcja domenowa, 1 komponent Livewire SFC, wpis w `routes/web.php` oraz link w `sidebar.blade.php`) oraz testy. Mieści się w jednym czytelnym PR. *(Uwaga: w repozytorium zamiast `pestphp/pest` skonfigurowany jest `phpunit/phpunit` z `Tests\TestCase` i `RefreshDatabase` na bazie PostgreSQL `flock_and_roll_test`, podobnie jak w `DashboardTest` i `RegistrationTest`.)*

---

## Cel i zakres

Dostarczenie działającego widoku `/lobby` dla zalogowanych użytkowników wraz z fundamentem bazy danych (`games`, `game_players`), enumami domenowymi (`GameStatus`, `GameMode`, `GameResult`) oraz transakcyjną akcją `CreateGameAction`. Przycisk „Rozpocznij grę” w modalu tworzy na tym etapie stub partii (`mode = single`, `status = abandoned`) przypisany do aktualnego gracza.

---

## Lista plików do utworzenia / modyfikacji

### 1. Enumy domenowe (`app/Domain/Game/Enums/`)

1. **`app/Domain/Game/Enums/GameStatus.php`** *(nowy)*
   - Backed enum `enum GameStatus: string`:
     - `case Waiting = 'waiting';`
     - `case InProgress = 'in_progress';`
     - `case Finished = 'finished';`
     - `case Abandoned = 'abandoned';`
   - Metoda `public function label(): string`:
     - `Waiting` → `'Oczekująca'`
     - `InProgress` → `'W trakcie'`
     - `Finished` → `'Zakończona'`
     - `Abandoned` → `'Porzucona'`

2. **`app/Domain/Game/Enums/GameMode.php`** *(nowy)*
   - Backed enum `enum GameMode: string`:
     - `case Single = 'single';`
     - `case Ai = 'ai';`
     - `case Pvp = 'pvp';`
   - Metoda `public function label(): string`:
     - `Single` → `'Gra solo'`
     - `Ai` → `'Z komputerem'`
     - `Pvp` → `'1v1'`

3. **`app/Domain/Game/Enums/GameResult.php`** *(nowy)*
   - Backed enum `enum GameResult: string`:
     - `case Win = 'win';`
     - `case Loss = 'loss';`
     - `case Draw = 'draw';`
   - Metoda `public function label(): string`:
     - `Win` → `'Wygrana'`
     - `Loss` → `'Przegrana'`
     - `Draw` → `'Remis'`

### 2. Migracje i fabryki (`database/`)

4. **`database/migrations/2026_12_17_000002_create_games_table.php`** *(nowy)*
   - Kolumny tabeli `games`:
     - `$table->id();`
     - `$table->string('code')->unique();`
     - `$table->string('mode')->default('single');`
     - `$table->string('status')->default('abandoned');`
     - `$table->timestamps();`

5. **`database/migrations/2026_12_17_000003_create_game_players_table.php`** *(nowy)*
   - Kolumny tabeli `game_players`:
     - `$table->id();`
     - `$table->foreignId('game_id')->constrained('games')->cascadeOnDelete();`
     - `$table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();`
     - `$table->smallInteger('seat')->default(1);`
     - `$table->string('result')->nullable();`
     - `$table->timestamps();`

6. **`database/factories/GameFactory.php`** *(nowy)*
   - `public function definition(): array` — generuje unikalny 6-znakowy `code`, `mode => GameMode::Single`, `status => GameStatus::Abandoned`.

7. **`database/factories/GamePlayerFactory.php`** *(nowy)*
   - `public function definition(): array` — `game_id => Game::factory()`, `user_id => User::factory()`, `seat => 1`, `result => null`.

### 3. Modele Eloquent (`app/Models/`)

8. **`app/Models/Game.php`** *(nowy)*
   - `#[Fillable(['code', 'mode', 'status'])]` (spójnie z `App\Models\User` i `App\Models\RegistrationKey`).
   - Docblock `@property` dla PHPStan (`$id`, `$code`, `$mode`, `$status`, `$created_at`, `$updated_at`).
   - `protected function casts(): array`:
     - `'mode' => GameMode::class`
     - `'status' => GameStatus::class`
   - `public function players(): HasMany` → `$this->hasMany(GamePlayer::class)`.

9. **`app/Models/GamePlayer.php`** *(nowy)*
   - `#[Fillable(['game_id', 'user_id', 'seat', 'result'])]`.
   - Docblock `@property` dla PHPStan (`$id`, `$game_id`, `$user_id`, `$seat`, `$result`, `$created_at`, `$updated_at`).
   - `protected function casts(): array`:
     - `'seat' => 'integer'`
     - `'result' => GameResult::class`
   - `public function game(): BelongsTo` → `$this->belongsTo(Game::class)`.
   - `public function user(): BelongsTo` → `$this->belongsTo(User::class)`.

10. **`app/Models/User.php`** *(modyfikacja)*
    - Dodanie relacji `public function gamePlayers(): HasMany` → `$this->hasMany(GamePlayer::class)`.

### 4. Logika domenowa (`app/Domain/Game/Actions/`)

11. **`app/Domain/Game/Actions/CreateGameAction.php`** *(nowy)*
    - `public function execute(User $user): Game`
      - Wykonuje operację wewnątrz `DB::transaction(function () use ($user): Game { ... })`.
      - Generuje unikalny 6-znakowy kod alfanumeryczny (np. pomocnicza metoda `private function generateUniqueCode(): string` losująca `Str::upper(Str::random(6))` w pętli `do ... while (Game::query()->where('code', $code)->exists())`).
      - Tworzy rekord `Game` (`code`, `mode => GameMode::Single`, `status => GameStatus::Abandoned`).
      - Tworzy powiązany rekord `GamePlayer` (`game_id => $game->id`, `user_id => $user->id`, `seat => 1`, `result => GameResult::Loss`).
      - Zwraca utworzony model `Game`.

### 5. Routing i UI (`/lobby`, Livewire SFC + Flux UI)

12. **`routes/web.php`** *(modyfikacja)*
    - Dodanie trasy:
      `Route::livewire('lobby', 'pages::lobby')->middleware(['auth'])->name('lobby');`

13. **`resources/views/pages/⚡lobby.blade.php`** *(nowy)*
    - Livewire 4 Single-File Component (zgodnie z konwencją `resources/views/pages/settings/⚡profile.blade.php`).
    - Właściwość publiczna `public bool $onlyActive = true;`.
    - Computed property `#[Computed] public function games(): Collection`:
      - Pobiera gry, w których uczestniczy zalogowany użytkownik (`Game::query()->whereHas('players', fn ($q) => $q->where('user_id', Auth::id()))`), z eager loadingiem `with(['players' => fn ($q) => $q->where('user_id', Auth::id())])`, posortowane od najnowszych (`latest('id')`).
      - Gdy `$this->onlyActive === true`, filtruje z wykluczeniem `GameStatus::Finished` oraz `GameStatus::Abandoned` (`whereNotIn('status', [GameStatus::Finished, GameStatus::Abandoned])`).
    - Metoda `public function createGame(CreateGameAction $action): void`:
      - Wywołuje `$game = $action->execute(Auth::user());`.
      - Zamyka modal (`Flux::modal('create-game')->close()`), czyści computed cache (`unset($this->games)`), opcjonalnie wywołuje `Flux::toast("Utworzono grę o kodzie {$game->code}.")`.
    - Widok Flux UI (wszystkie etykiety i komunikaty po polsku):
      - Nagłówek strony (np. „Lobby gier”) oraz przycisk otwierający modal (`<flux:modal.trigger name="create-game">`) z etykietą „Nowa gra”.
      - Przełącznik / checkbox (`<flux:checkbox wire:model.live="onlyActive" label="Tylko aktywne gry" />`).
      - Lista / tabela gier wyświetlająca: kod gry, tryb (`$game->mode->label()`), status (`$game->status->label()`), wynik gracza (`$player->result?->label() ?? '—'`), datę utworzenia oraz czytelny stan pusty (empty state) po polsku.
      - `<flux:modal name="create-game">`: zawiera nagłówek po polsku oraz wyłącznie przycisk zatwierdzający „Rozpocznij grę” (`type="submit"` wywołujący `wire:submit="createGame"`).

14. **`resources/views/layouts/app/sidebar.blade.php`** *(modyfikacja)*
    - Dodanie pozycji nawigacji prowadzącej do `route('lobby')` (`:current="request()->routeIs('lobby')"`, `wire:navigate`, polska etykieta np. „Lobby”).

---

## Wpływ na bazę danych i współbieżność

- **Migracje:** Wymagane 2 nowe migracje (`create_games_table`, `create_game_players_table`) uruchamiane na PostgreSQL.
- **Współbieżność:** `CreateGameAction::execute()` obejmuje utworzenie `Game` i `GamePlayer` pojedynczą transakcją `DB::transaction()`. Unikalność kodu gry gwarantuje pętla sprawdzająca w `generateUniqueCode()` wsparta indeksem `UNIQUE` na kolumnie `games.code`. Blokada `lockForUpdate()` nie jest tu wymagana, ponieważ akcja wyłącznie wstawia nowy rekord `games` (nie mutuje istniejącego stanu gry).
- **`games.state` (`JSONB`):** Brak wpływu w tym PR — kolumna `state` zostanie dodana przy wdrażaniu silnika rozgrywki.

---

## Plan testów (`tests/Feature/LobbyTest.php`)

Testy uruchamiane przeciwko bazie PostgreSQL `flock_and_roll_test` (`RefreshDatabase`):

- `test_guests_are_redirected_to_login_from_lobby` / `it('redirects unauthenticated users to login')`: niezalogowany użytkownik wchodzący na `/lobby` jest przekierowywany na `route('login')`.
- `it('displays only games belonging to the authenticated user')`: zalogowany użytkownik widzi własne gry, a gry innych użytkowników nie są renderowane.
- `it('hides finished and abandoned games by default')`: przy domyślnie aktywnym filtrze (`onlyActive = true`) gry o statusach `finished` i `abandoned` są ukryte, natomiast gry `waiting` i `in_progress` są widoczne.
- `it('shows finished and abandoned games when the active filter is disabled')`: po ustawieniu `onlyActive = false` widoczne są również gry `finished` oraz `abandoned`.
- `it('creates an abandoned single-player game and player record when starting a game')` *(happy path)*: wywołanie akcji `createGame` w komponencie Livewire tworzy rekord w `games` (niepusty, unikalny `code`, `mode = single`, `status = abandoned`) oraz rekord w `game_players` (`user_id` = zalogowany użytkownik, `seat = 1`, `result = loss`).
- `it('displays polish labels for game status, mode, and result')`: weryfikacja metod `label()` w enumach `GameStatus`, `GameMode`, `GameResult` oraz polskich etykiet na stronie `/lobby`.
- **Weryfikacja końcowa:** `composer test` (`pint --parallel --test`, `phpstan analyse`, `php artisan test`).

---

## Ustalenia produktowe

1. **Wartość `result` w `CreateGameAction`:** Przyjęto `GameResult::Loss` (`loss`), spójnie ze statusem `abandoned` i kryteriami akceptacji w `SUP-8`.
2. **Nawigacja boczna:** Link do `route('lobby')` zostanie dodany w `resources/views/layouts/app/sidebar.blade.php`.

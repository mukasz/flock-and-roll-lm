# Plan 017: Dołączanie do pokoju przez link i live odświeżanie poczekalni

- **Zadanie Linear:** [SUP-30 — M4-02: Dołączanie do pokoju przez link i live odświeżanie poczekalni](https://linear.app/superfarmer-lite-lm/issue/SUP-30/m4-02-dolaczanie-do-pokoju-przez-link-i-live-odswiezanie-poczekalni)
- **Branch:** `sup-30`
- **Baza:** `master` (`507f197`)

## Cel i zakres

Umożliwienie zalogowanym graczom (łącznie do 5 osób, miejsca `1–5`) dołączania do oczekującego pokoju PvP przez link `GET /games/join/{code}` z pełną transakcyjnością (`DB::transaction()` + `lockForUpdate()`), bezpieczną obsługą ponownego wejścia w ten sam link oraz czytelnymi polskimi komunikatami błędu w `/lobby`. Poczekalnia automatycznie odświeża listę graczy dzięki już aktywnemu `wire:poll.2s.visible` w `resources/views/pages/games/⚡show.blade.php`.

> **Ocena atomowości:** Zadanie obejmuje **5–6 małych plików produkcyjnych + testy** — mieści się w jednym czytelnym Pull Requeście.
> **Uwaga dot. frameworka testów:** Opis w Linearze wspomina o Pest, jednak repozytorium używa **PHPUnit 12** (`extends TestCase`, metody `test_...()`). Wszystkie testy muszą być napisane w PHPUnit na bazie PostgreSQL (`flock_and_roll_test`).
> **Uwaga dot. `wire:poll.2s`:** W `master` (`507f197`, po PR #25) dyrektywa `wire:poll.2s.visible` jest już obecna w `resources/views/pages/games/⚡show.blade.php` poprzez `shouldPoll()` (`$this->game->mode === GameMode::Pvp && $this->game->status->isActive()`). W tym PR wystarczy potwierdzić to zachowanie testem (oraz zaktualizować `inviteUrl()` na `route('games.join', $this->game->code)`).

## Lista plików do utworzenia / modyfikacji

### 1. `app/Domain/Game/Exceptions/CannotJoinGameException.php` *(nowy plik)*
Wyjątek dziedziczący po `\DomainException` z fabrykami statycznymi i polskimi komunikatami (zgodnie z `.agent/skills/game-domain-patterns/SKILL.md`):
- `public static function notFound(): self` — `Nie znaleziono pokoju o podanym kodzie.`
- `public static function forMode(GameMode $mode): self` — `Do tego trybu gry ({$mode->label()}) nie można dołączyć przez link.`
- `public static function forStatus(GameStatus $status): self` — `Nie można dołączyć do gry w statusie '{$status->label()}'.`
- `public static function roomFull(int $maxPlayers): self` — `Pokój jest pełny (maksymalnie {$maxPlayers} graczy).`
- `public static function alreadyLeft(): self` — `Opuściłeś już ten pokój i nie możesz do niego wrócić.`

### 2. `app/Domain/Game/DTO/GameState.php` *(modyfikacja)*
Dodanie metody pomocniczej do rezerwacji nowego miejsca przy stole z zachowaniem inwariantu puli banku:
- `public function addSeat(int $seat): void`
  - Waliduje `$seat >= 1` (`InvalidArgumentException`).
  - Waliduje, że miejsce jeszcze nie istnieje (`! array_key_exists($seat, $this->seats)` → `InvalidArgumentException`).
  - Tworzy `$this->seats[$seat] = self::emptyPool();`.
  - Przenosi 1 królika startowego z banku na nowe miejsce: `$this->transferFromBank($seat, Animal::Rabbit, 1);`.

### 3. `app/Domain/Game/Actions/JoinGameAction.php` *(nowy plik)*
Atomowa akcja domenowa (zgodnie z `.agent/skills/game-concurrency-actions/SKILL.md`):
- Stała: `public const int MAX_PLAYERS = 5;`
- Sygnatura: `public function execute(string $code, User $user): Game`
- Przebieg wewnątrz `DB::transaction()`:
  1. Normalizacja kodu: `$normalizedCode = Str::upper(trim($code));`
  2. Blokada pesymistyczna wiersza gry:
     ```php
     $lockedGame = Game::query()
         ->where('code', $normalizedCode)
         ->lockForUpdate()
         ->first();

     if (! $lockedGame instanceof Game) {
         throw CannotJoinGameException::notFound();
     }
     ```
  3. Walidacja trybu i statusu:
     - `if ($lockedGame->mode !== GameMode::Pvp)` → `throw CannotJoinGameException::forMode($lockedGame->mode);`
     - `if ($lockedGame->status !== GameStatus::Waiting)` → `throw CannotJoinGameException::forStatus($lockedGame->status);`
  4. Sprawdzenie, czy użytkownik już ma rekord w `game_players` dla tej gry:
     - `$existingPlayer = $lockedGame->players()->where('user_id', $user->id)->first();`
     - Jeśli `$existingPlayer instanceof GamePlayer`:
       - Jeśli `$existingPlayer->result === null` → bezpieczny zwrot `$lockedGame` (bez duplikowania wiersza i bez mutacji stanu).
       - Jeśli `$existingPlayer->result !== null` → `throw CannotJoinGameException::alreadyLeft();` *(patrz pytanie 1 w sekcji Niejasności)*.
  5. Wyznaczenie pierwszego wolnego miejsca z zakresu `1..self::MAX_PLAYERS` (niezajętego przez żaden istniejący rekord w `$lockedGame->players()->pluck('seat')`):
     - Ponieważ w `PvpGameStrategy::abandon()` rekord gościa, który opuścił poczekalnię, zostaje w DB z `result = Loss`, wyznaczamy miejsce względem **wszystkich** zajętych numerów `seat` (unikalność `seat` w obrębie `game_id`).
     - Jeśli brak wolnego miejsca (5 zajętych rekordów `game_players` / `count >= MAX_PLAYERS`) → `throw CannotJoinGameException::roomFull(self::MAX_PLAYERS);`
  6. Mutacja stanu `games.state`:
     - `$state = GameState::fromArray($lockedGame->state ?? []);`
     - `$state->addSeat($seat);`
     - `$state->appendLog(['turn' => $lockedGame->turn_count, 'seat' => $seat, 'type' => 'join', 'summary' => "Miejsce {$seat}: {$user->name} dołączył do pokoju."]);`
     - `$lockedGame->update(['state' => $state->toArray()]);`
  7. Utworzenie rekordu `GamePlayer`:
     - `user_id => $user->id`, `seat => $seat`, `is_ai => false`, `result => null`.
  8. Zwrot `$lockedGame`.

> Małe metody pomocnicze w `JoinGameAction` (Clean Code): `lockGameByCode()`, `ensureJoinable()`, `nextAvailableSeat()`, `addPlayerToState()`.

### 4. `app/Http/Controllers/GameController.php` *(modyfikacja)*
Dodanie metody:
```php
public function join(Request $request, string $code, JoinGameAction $action): RedirectResponse
```
- Sprawdza `$user = $request->user(); abort_unless($user instanceof User, 403);`.
- Wywołuje `$game = $action->execute($code, $user);`.
- Łapie `CannotJoinGameException` i przekierowuje na `route('lobby')` z `->with('error', $exception->getMessage())`.
- W przypadku powodzenia przekierowuje na `route('games.show', $game)`.

### 5. `routes/web.php` *(modyfikacja)*
Wewnątrz grupy `Route::middleware(['auth'])->group(...)`, **przed** `games/{game:code}`:
```php
Route::get('games/join/{code}', [GameController::class, 'join'])->name('games.join');
```
*(Używamy surowego parametru `{code}`, a nie `{game:code}`, aby nieistniejący kod trafił do `JoinGameAction` i zwrócił czytelny polski komunikat błędu + redirect do `/lobby` zamiast surowego `404`.)*

### 6. `resources/views/pages/⚡lobby.blade.php` *(modyfikacja)*
Dodanie bloku wyświetlającego flash `session('error')` obok istniejącego `session('status')` (obecnie `/lobby` nie renderuje błędów sesji!):
```blade
@if (session('error'))
    <div class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/50 dark:text-red-300" role="alert" data-test="lobby-error-alert">
        {{ session('error') }}
    </div>
@endif
```

### 7. `resources/views/pages/games/⚡show.blade.php` *(drobna modyfikacja)*
- W `inviteUrl()` zamienić `url('/games/join/'.$this->game->code)` na `route('games.join', ['code' => $this->game->code])`.
- W `shouldPoll()` pozostaje `wire:poll.2s.visible` (do ewentualnego zawężenia wyłącznie do `Waiting`, jeśli taka będzie decyzja — patrz pytanie 2).

### 8. Testy (PHPUnit 12 + PostgreSQL)
- `tests/Unit/Domain/Game/GameStateTest.php` *(aktualizacja)* — testy `addSeat()` (transfer królika z banku, wyjątki dla `seat < 1` i zduplikowanego miejsca).
- `tests/Feature/Game/JoinGameTest.php` *(nowy plik)* — pełny zestaw testów HTTP + DB + widok poczekalni.

## Wpływ na bazę danych i współbieżność

- **Migracje:** **Brak nowej migracji.** Tabele `games` i `game_players` mają już wszystkie wymagane kolumny (`code`, `mode`, `status`, `state`, `game_id`, `user_id`, `seat`, `is_ai`, `result`).
- **Transakcyjność i blokady:**
  - `JoinGameAction::execute()` wykonuje całe sprawdzenie + przydzielenie miejsca + aktualizację `games.state` + `INSERT` do `game_players` wewnątrz jednej `DB::transaction()` z `lockForUpdate()` na wierszu `games` wyszukanym po `code`.
  - Chroni to przed race condition, gdy 2 graczy kliknie link zaproszenia w tym samym momencie (nie dostaną tego samego `seat` i nie przekroczą limitu 5 graczy).
- **Spójność `games.state` (`JSONB`):**
  - `GameState::addSeat($seat)` atomowo zdejmuje 1 królika z `bank.rabbit` i dodaje go do `seats.{seat}.rabbit` (suma zwierząt w banku i u graczy nie przekracza puli z `Animal`).
  - Każde nowe dołączenie dopisuje wpis `type: 'join'` do `games.state['log']`.

## Plan testów w PHPUnit (Checklist przypadków brzegowych)

### `tests/Unit/Domain/Game/GameStateTest.php`
1. `test_add_seat_initializes_herd_and_transfers_starting_rabbit_from_bank()`
2. `test_add_seat_throws_for_invalid_or_duplicate_seat()`

### `tests/Feature/Game/JoinGameTest.php`
1. `test_guest_is_redirected_to_login_when_visiting_join_link()` — brak zmian w DB.
2. `test_players_two_through_five_can_join_pvp_waiting_room_via_link()` — przydzielane są kolejne miejsca `2, 3, 4, 5`, `is_ai = false`, `result = null`, bank królików maleje o 1 na każdego gracza (`60 - 5 = 55`), każde miejsce ma 1 królika, w `games.state['log']` są 4 wpisy `type = 'join'`, redirect do `route('games.show', $game)`.
3. `test_join_link_is_case_insensitive_for_game_code()` — wejście na `/games/join/{lowercase_code}` znajduje pokój.
4. `test_sixth_player_is_rejected_with_polish_error_in_lobby()` — redirect do `route('lobby')`, flash `error` + widoczny `data-test="lobby-error-alert"`, brak 6. gracza w DB i brak zmian w banku.
5. `test_invalid_game_code_redirects_to_lobby_with_error_message()` — redirect do `route('lobby')`, widoczny komunikat błędu.
6. `test_cannot_join_single_player_or_ai_game()` — wszystkie nieobsługiwane tryby (`single`, `ai`) przekierowują do `/lobby` z błędem, brak zmian w DB.
7. `test_cannot_join_game_in_non_waiting_statuses()` — pętla po `GameStatus::InProgress`, `GameStatus::Finished`, `GameStatus::Abandoned` (brak zmian w DB, redirect do `/lobby` z błędem).
8. `test_existing_active_participant_reopening_join_link_is_redirected_without_duplicating_player()` — zarówno host (`seat = 1`), jak i gość (`seat = 2`) dostają redirect do `route('games.show', $game)`, bez duplikatu w `game_players` i bez ponownego pobrania królika z banku.
9. `test_player_who_already_left_waiting_room_cannot_rejoin_it()` — gość z `result = Loss` otrzymuje redirect do `/lobby` z błędem.
10. `test_waiting_room_renders_polling_and_updated_player_list_after_guest_joins()` — weryfikacja `wire:poll.2s.visible`, `2 / 5 graczy`, `waiting-player-seat-1`, `waiting-player-seat-2` oraz braku `wire:poll` w trybie `single`.

## Niejasności / Pytania przed startem

1. **Gracz, który wcześniej opuścił poczekalnię (`result = Loss`):** Plan zakłada, że nie może wrócić przez link (`alreadyLeft()`), a jego stary `seat` nie jest ponownie przydzielany (limit 5 rekordów `game_players`). Jeśli wolisz, aby po opuszczeniu poczekalni miejsce było zwalniane i gracz mógł dołączyć ponownie, daj znać przed implementacją.
2. **`shouldPoll()` w `⚡show.blade.php`:** Obecnie na `master` polling (`wire:poll.2s.visible`) działa dla `GameMode::Pvp && status->isActive()` (czyli `Waiting` i `InProgress`). Opis SUP-30 wspomina o `wire:poll.2s` „wyłącznie dla statusu `waiting`”. Zostawiamy `isActive()` (żeby nie psuć przygotowania pod M4-03/M4-04), czy zawęzić wyłącznie do `GameStatus::Waiting`?

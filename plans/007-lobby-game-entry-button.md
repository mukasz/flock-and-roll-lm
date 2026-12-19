# Plan 007: Przycisk powrotu / wejścia do gry na liście partii w `/lobby`

- **Zadanie Linear:** [SUP-18](https://linear.app/superfarmer-lite-lm/issue/SUP-18/m2-przycisk-powrotu-wejscia-do-gry-na-liscie-partii-w-lobby) — *M2: Przycisk powrotu / wejścia do gry na liście partii w /lobby*
- **Branch:** `sup-18`
- **Atomowość PR:** Tak — 1 mały PR (1–2 pliki produkcyjne + testy feature).

---

## Cel i zakres

Umożliwienie użytkownikowi bezpośredniego przejścia z listy partii w `/lobby` do konkretnej gry (`/games/{code}`), z wizualnym rozróżnieniem gier aktywnych (**„Wznów grę”**) od archiwalnych (**„Podgląd”**). Zakres nie wymaga zmian w routingu ani autoryzacji, ponieważ trasa `GET /games/{game:code}` (`games.show`) oraz weryfikacja uczestnictwa (`403` dla obcych gier) już istnieją i zostaną pokryte testami regresyjnymi.

---

## Lista plików do utworzenia / modyfikacji

1. **`app/Domain/Game/Enums/GameStatus.php`** *(modyfikacja — opcjonalne, zalecane dla czystości domeny)*
   - Dodanie metody pomocniczej:
     ```php
     public function isActive(): bool
     ```
     Zwraca `true` dla `self::Waiting` oraz `self::InProgress`, `false` dla `self::Finished` i `self::Abandoned`. Dzięki temu widok `/lobby` nie duplikuje listy statusów w szablonie Blade.

2. **`resources/views/pages/⚡lobby.blade.php`** *(modyfikacja)*
   - W tabeli listy gier (`@foreach ($this->games as $game)`):
     - Dodanie nagłówka kolumny akcji (np. `<th scope="col" class="px-4 py-3 text-right font-medium">Akcja</th>`).
     - Opcjonalne uczynienie kodu gry (`{{ $game->code }}`) klikalnym linkiem `<a href="{{ route('games.show', $game) }}" ...>` prowadzącym do planszy gry (z subtelnym hover/underline).
     - Dodanie komórki `<td>` wyrównanej do prawej z przyciskiem Flux UI kierującym do `route('games.show', $game)`:
       - gdy `$game->status->isActive()`:
         - `<flux:button href="{{ route('games.show', $game) }}" variant="primary" size="sm" data-test="resume-game-{{ $game->code }}">Wznów grę</flux:button>`
       - w przeciwnym razie (`Finished` / `Abandoned`):
         - `<flux:button href="{{ route('games.show', $game) }}" variant="ghost" size="sm" data-test="view-game-{{ $game->code }}">Podgląd</flux:button>`
   - Sprawdzenie, czy filtr `onlyActive` w `games()` działa bez zmian (nadal ukrywa `Finished` i `Abandoned` domyślnie).

3. **`tests/Feature/LobbyTest.php`** *(modyfikacja — testy zgodne z istniejącą konwencją klasy `LobbyTest`)*
   - Dopisanie scenariuszy opisanych w sekcji poniżej.

---

## Weryfikacja stanu obecnego (bez zmian w tych plikach)

- **`routes/web.php`** — trasa `Route::livewire('games/{game:code}', 'pages::games.show')->name('games.show');` już istnieje w grupie `middleware(['auth'])`.
- **`resources/views/pages/games/⚡show.blade.php`** — metoda `mount(Game $game)` weryfikuje, czy `Auth::id()` znajduje się w `$game->players()`, i wywołuje `abort_unless($player instanceof GamePlayer, 403);` dla nieuprawnionych użytkowników.
- **`app/Models/Game.php`** — nie wymaga `getRouteKeyName()`, ponieważ trasa jawnie wiąże parametr przez `{game:code}`.

---

## Wpływ na bazę danych i współbieżność

- **Migracje:** Nie wymagane.
- **Transakcje i blokady (`DB::transaction()` + `lockForUpdate()`):** Nie wymagane — zmiana dotyczy wyłącznie operacji odczytu (`GET /lobby` i nawigacji do `GET /games/{game:code}`).
- **Struktura `games.state` (`JSONB`):** Bez zmian.

---

## Plan testów w Pest / PHPUnit (Checklist przypadków)

W pliku `tests/Feature/LobbyTest.php` (zachowując styl metod `public function test_...()` używany w repozytorium; uruchamiane przez `php artisan test` na bazie `flock_and_roll_test`):

- [ ] `it('wyświetla link „Wznów grę” do route games.show dla gier waiting i in_progress')` — weryfikuje obecność `href` równego `route('games.show', $game)` oraz etykiety **„Wznów grę”** (wariant `primary`) dla obu statusów aktywnych.
- [ ] `it('wyświetla link „Podgląd” do route games.show dla gier finished i abandoned po odznaczeniu filtra')` — po ustawieniu `onlyActive` na `false` weryfikuje obecność linku do `/games/{code}` z etykietą **„Podgląd”** (nie **„Wznów grę”**) dla gier zakończonych i porzuconych.
- [ ] `it('pozwala uczestnikowi otworzyć swoją grę pod linkiem z lobby (200) i blokuje obcego użytkownika (403)')` — `GET route('games.show', $game)` zwraca `200` dla gracza należącego do partii (zarówno aktywnej, jak i zakończonej/porzuconej) oraz `403` dla innego zalogowanego użytkownika.
- [ ] `it('przekierowuje gościa z games.show do logowania')` — niezalogowany użytkownik próbujący wejść na `/games/{code}` trafia na `route('login')`.
- [ ] `it('zwraca poprawną wartość GameStatus::isActive() dla wszystkich statusów')` — sprawdza `Waiting` (`true`), `InProgress` (`true`), `Finished` (`false`), `Abandoned` (`false`).

---

## Uwagi / Decyzje

- Brak otwartych pytań blokujących start — wymagania w SUP-18 są kompletne i spójne z istniejącym routingiem oraz autoryzacją.
- Uwaga dla Implementera: przed zakończeniem upewnij się, że wszystkie testy przechodzą (`php artisan test`) na bazie PostgreSQL `flock_and_roll_test`, a dla komponentu `<flux:button href="...">` generowany jest poprawny link `<a>` z atrybutem `href`.

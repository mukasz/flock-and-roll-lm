# Plan 008: Inicjalizacja stada gracza i banku, atomowe transfery zwierząt oraz podgląd zasobów na ekranie gry

- **Zadanie Linear:** [SUP-21](https://linear.app/superfarmer-lite-lm/issue/SUP-21/inicjalizacja-stada-gracza-i-banku-atomowe-transfery-zwierzat-oraz) — *Inicjalizacja stada gracza i banku, atomowe transfery zwierząt oraz podgląd zasobów na ekranie gry*
- **Branch:** `sup-21`
- **Atomowość PR:** Tak — 1 spójny PR (3 nowe klasy w `app/Domain/Game/`, 1 modyfikacja strategii, 1 modyfikacja widoku gry, opcjonalna aktualizacja fabryki + testy).

---

## Cel i zakres

Wprowadzenie pełnego modelu zasobów rozgrywki (`bank` oraz `seats` ze stadami graczy) w kolumnie `games.state` (`JSONB`) wraz z enumem `Animal`, silnie typowanym DTO `GameState` i atomowymi operacjami transferu zwierząt w obie strony (`bank <-> gracz`). Każda nowa gra będzie inicjalizowana z pełnym bankiem pomniejszonym o 1 królika na gracza, a ekran gry (`resources/views/pages/games/⚡show.blade.php`) wyświetli aktualne stado zalogowanego gracza oraz pozostałą pulę banku.

---

## Lista plików do utworzenia / modyfikacji

1. **`app/Domain/Game/Enums/Animal.php`** *(nowy)*
   - Backed enum `enum Animal: string`:
     - `case Rabbit = 'rabbit';`
     - `case Sheep = 'sheep';`
     - `case Pig = 'pig';`
     - `case Cow = 'cow';`
     - `case Horse = 'horse';`
     - `case SmallDog = 'small_dog';`
     - `case BigDog = 'big_dog';`
   - Metody pomocnicze:
     ```php
     public function bankLimit(): int
     ```
     (`Rabbit`: 60, `Sheep`: 24, `Pig`: 20, `Cow`: 12, `Horse`: 6, `SmallDog`: 4, `BigDog`: 2)
     ```php
     public function rabbitValue(): int
     ```
     (`Rabbit`: 1, `Sheep`: 6, `Pig`: 12, `Cow`: 36, `Horse`: 72, `SmallDog`: 6, `BigDog`: 36)
     ```php
     public function label(): string
     ```
     (`Królik`, `Owca`, `Świnia`, `Krowa`, `Koń`, `Mały pies`, `Duży pies`)

2. **`app/Domain/Game/Exceptions/InsufficientAnimalsException.php`** *(nowy)*
   - Rozszerza `\RuntimeException` (spójnie z pozostałymi wyjątkami w `app/Domain/Game/Exceptions/`).
   - Nazwane konstruktory statyczne:
     ```php
     public static function inBank(Animal $animal, int $requested, int $available): self
     public static function inHerd(int $seat, Animal $animal, int $requested, int $available): self
     ```

3. **`app/Domain/Game/DTO/GameState.php`** *(nowy)*
   - Silnie typowane DTO mapujące `games.state` (`JSONB`) i pilnujące zachowania sumy kontrolnej puli zwierząt przy każdym transferze (nie modyfikuje stanu, jeśli walidacja lub sprawdzenie dostępności rzuci wyjątek).
   - Zastosowanie mutowalnego DTO pozwala bezpośrednio zwracać faktycznie przeniesioną liczbę sztuk (`int`) z metod transferu.
   - Sygnatury kluczowych metod:
     ```php
     /** @param list<int> $seats */
     public static function initial(array $seats): self

     /** @param array<string, mixed> $state */
     public static function fromArray(array $state): self

     /** @return array<string, mixed> */
     public function toArray(): array

     public function bankCount(Animal $animal): int

     public function herdCount(int $seat, Animal $animal): int

     /** @return array<string, int> */
     public function bank(): array

     /** @return array<string, int> */
     public function herd(int $seat): array

     public function transferFromBank(int $seat, Animal $animal, int $amount, bool $allowPartial = false): int

     public function transferToBank(int $seat, Animal $animal, int $amount): int
     ```
   - Zachowanie:
     - `initial(array $seats)`: waliduje niepustą listę unikalnych numerów miejsc (`$seat >= 1`), inicjuje bank wartościami `Animal::bankLimit()`, stada zerami, a następnie dla każdego miejsca wywołuje `transferFromBank($seat, Animal::Rabbit, 1)`. Ustawia `last_roll` na `null`.
     - `fromArray(array $state)`: mapuje `bank` (domyślnie `0` dla brakujących gatunków), `seats` (normalizując klucze miejsc do `int` oraz brakujące gatunki do `0`), `last_roll` (domyślnie `null`) i zachowuje ewentualne dodatkowe klucze z `state` (np. przyszły `log`) przy `toArray()`.
     - `transferFromBank(...)`:
       - waliduje `$amount >= 0` (`\InvalidArgumentException`) oraz istnienie `$seat` (`\InvalidArgumentException`);
       - dla `$amount === 0` zwraca `0`;
       - gdy `$allowPartial === false` i `$available < $amount`: rzuca `InsufficientAnimalsException::inBank(...)`;
       - w przeciwnym razie przenosi `$moved = $allowPartial ? min($amount, $available) : $amount` z banku do stada gracza i zwraca `$moved`.
     - `transferToBank(...)`:
       - waliduje `$amount >= 0` (`\InvalidArgumentException`) oraz istnienie `$seat` (`\InvalidArgumentException`);
       - dla `$amount === 0` zwraca `0`;
       - gdy `$available < $amount`: rzuca `InsufficientAnimalsException::inHerd(...)`;
       - w przeciwnym razie przenosi `$amount` ze stada gracza do banku i zwraca `$amount`.

4. **`app/Domain/Game/Strategies/SinglePlayerStrategy.php`** *(modyfikacja)*
   - Zmiana w `initialState(): array` na:
     ```php
     return GameState::initial([1])->toArray();
     ```
   - `CreateGameAction::createGameWithPlayers()` już wywołuje `$strategy->initialState()` wewnątrz `DB::transaction()`, więc zapis początkowego banku (59 królików) i stada gracza (1 królik) następuje atomowo bez konieczności modyfikowania `CreateGameAction.php`.

5. **`resources/views/pages/games/⚡show.blade.php`** *(modyfikacja)*
   - Cienka warstwa UI bez logiki domenowej — delegacja odczytu do `GameState::fromArray($this->game->state ?? [])`.
   - Dodanie metod pomocniczych w komponencie SFC:
     ```php
     public function gameState(): GameState
     public function playerHerdCount(Animal $animal): int
     public function bankCount(Animal $animal): int
     ```
     (lub `gameState()` + wywołania `$this->gameState()->herdCount($this->currentPlayer->seat, $animal)` i `bankCount($animal)` w szablonie Blade).
   - Dodanie dwóch czytelnych sekcji w szablonie:
     - **Twoje stado** (`data-test="player-herd-panel"`) — iteracja po `Animal::cases()` z `$animal->label()` oraz aktualną liczbą sztuk gracza.
     - **Bank** (`data-test="bank-panel"`) — iteracja po `Animal::cases()` z `$animal->label()` oraz liczbą pozostałych sztuk w banku.

6. **`database/factories/GameFactory.php`** *(modyfikacja — opcjonalna, zalecana)*
   - Zastąpienie `'state' => ['last_roll' => null]` przez `'state' => GameState::initial([1])->toArray()`, aby domyślne fabryki generowały spójny stan `JSONB`.

7. **Testy (PHPUnit — zgodnie z konwencją repozytorium)**
   - `tests/Unit/Domain/Game/AnimalTest.php` *(nowy)*
   - `tests/Unit/Domain/Game/GameStateTest.php` *(nowy)*
   - `tests/Feature/Game/CreateGameTest.php` *(modyfikacja — aktualizacja istniejącej asercji `assertSame(['last_roll' => null], $game->state)` oraz dodanie asercji stanu początkowego i widoku)*

---

## Wpływ na bazę danych i współbieżność

- **Migracje:** Nie wymagane — kolumna `games.state` (`JSONB`) już istnieje.
- **Transakcje i blokady:** `CreateGameAction::execute()` już wykonuje tworzenie gry i graczy wewnątrz `DB::transaction()`. Ekran `games/⚡show.blade.php` wykonuje wyłącznie odczyt — nie wymaga blokad `lockForUpdate()`.
- **Docelowa struktura `games.state` (`JSONB`):**
  ```json
  {
    "last_roll": null,
    "bank": {
      "rabbit": 59,
      "sheep": 24,
      "pig": 20,
      "cow": 12,
      "horse": 6,
      "small_dog": 4,
      "big_dog": 2
    },
    "seats": {
      "1": {
        "rabbit": 1,
        "sheep": 0,
        "pig": 0,
        "cow": 0,
        "horse": 0,
        "small_dog": 0,
        "big_dog": 0
      }
    }
  }
  ```

---

## Plan testów w PHPUnit (Checklist przypadków)

> Uwaga: repozytorium używa klas PHPUnit (`extends TestCase`, metody `public function test_...()`), uruchamianych przez `php artisan test` na bazie PostgreSQL (`flock_and_roll_test`).

### `tests/Unit/Domain/Game/AnimalTest.php`
- [ ] `test_all_seven_animals_have_expected_bank_limits()` — sprawdza limity `60, 24, 20, 12, 6, 4, 2`.
- [ ] `test_all_seven_animals_have_expected_rabbit_values()` — sprawdza wartości `1, 6, 12, 36, 72, 6, 36`.
- [ ] `test_all_seven_animals_have_polish_labels()` — sprawdza niepuste polskie etykiety dla wszystkich 7 przypadków.

### `tests/Unit/Domain/Game/GameStateTest.php`
- [ ] `test_initial_state_gives_one_rabbit_to_each_player_and_preserves_total_pool()` — sprawdza dla 1 gracza (`59` królików w banku, `1` u gracza) oraz wielu graczy (np. `[1, 2]` -> `58` w banku, po `1` u graczy) oraz inwariant `bank + sum(seats) === bankLimit()` dla każdego gatunku.
- [ ] `test_initial_rejects_empty_or_duplicate_seats()` — walidacja wejścia `initial([])` i `initial([1, 1])`.
- [ ] `test_from_array_and_to_array_round_trip_preserves_state_and_extra_keys()` — weryfikuje serializację/deserializację `bank`, `seats`, `last_roll` i dodatkowych kluczy (np. `log`).
- [ ] `test_from_array_fills_missing_animals_with_zero()` — sprawdza bezpieczny odczyt starszych/niepełnych rekordów `games.state`.
- [ ] `test_transfer_from_bank_moves_full_amount_and_preserves_total_pool()` — pełny transfer w trybie ścisłym (`$allowPartial = false`).
- [ ] `test_transfer_from_bank_allows_partial_transfer_when_breeding()` — gdy w banku mniej niż żądano i `$allowPartial = true`, przenosi `min($amount, $available)` i zwraca faktyczną liczbę; przy pustym banku zwraca `0`.
- [ ] `test_transfer_from_bank_throws_and_leaves_state_unchanged_when_insufficient_in_strict_mode()` — rzuca `InsufficientAnimalsException` i nie mutuje ani banku, ani stada.
- [ ] `test_transfer_to_bank_returns_animals_to_bank_and_preserves_total_pool()` — poprawny zwrot zwierząt ze stada gracza do banku.
- [ ] `test_transfer_to_bank_throws_and_leaves_state_unchanged_when_player_lacks_animals()` — rzuca `InsufficientAnimalsException` przy próbie oddania większej liczby niż posiadana.
- [ ] `test_transfers_reject_negative_amount_and_unknown_seat()` — weryfikuje wyjątki `\InvalidArgumentException`.

### `tests/Feature/Game/CreateGameTest.php`
- [ ] Aktualizacja `test_authenticated_user_can_create_single_player_game_via_post()` — sprawdzenie, że `games.state` zawiera `last_roll => null`, `bank.rabbit === 59`, pozostałe gatunki na limitach oraz `seats[1].rabbit === 1` i pozostałe gatunki na `0`.
- [ ] `test_game_screen_renders_player_herd_and_bank_pools()` — po otwarciu `route('games.show', $game)` w odpowiedzi widać sekcje `player-herd-panel` (**Twoje stado**) oraz `bank-panel` (**Bank**) ze wszystkimi 7 polskimi nazwami gatunków i poprawnymi liczbami sztuk (w tym `1` królik u gracza i `59` w banku).

---

## Uwagi / Decyzje

- `CreateGameAction.php` deleguje budowę stanu do `SinglePlayerStrategy::initialState()`, dlatego wystarczy zaktualizować `SinglePlayerStrategy::initialState()` zamiast duplikować inicjalizację w dwóch miejscach.
- `RollPhaseHandler.php` nadpisuje wyłącznie klucz `last_roll`, więc nie koliduje z nowymi kluczami `bank` i `seats`.
- Test `TurnLoopTest.php` nie wymaga zmian (przekazuje własny `state` i nie asercji nad całym `state`).
- Brak blokujących pytań produktowych — zakres SUP-21 jest kompletny i gotowy do implementacji.

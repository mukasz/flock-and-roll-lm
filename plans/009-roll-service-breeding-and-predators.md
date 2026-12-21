# Plan 009: Implementacja rzutu kostkami, rozmnażania stada i obsługi drapieżników (`RollService`)

- **Zadanie Linear:** [SUP-22](https://linear.app/superfarmer-lite-lm/issue/SUP-22/implementacja-rzutu-kostkami-rozmnazania-stada-i-obslugi-drapieznikow) — *Implementacja rzutu kostkami, rozmnażania stada i obsługi drapieżników (RollService)*
- **Branch:** `sup-22`
- **Atomowość PR:** Tak — 1 spójny PR (3 nowe klasy domenowe + aktualizacja `RollPhaseHandler`, drobna aktualizacja `GameState` i `⚡show.blade.php` + testy PHPUnit).

---

## Cel i zakres

Implementacja logiki fazy `roll` w `app/Domain/Game/Services/RollService.php`: transakcyjne losowanie obu 12-ściennych kostek (`green`, `red`), rozmnażanie stada ograniczone pulą banku (`GameState::transferFromBank(..., allowPartial: true)`), obsługa ataków lisa i wilka z ochroną psami obronnymi (`GameState::transferToBank(...)`) oraz zapis ostatniego rzutu (`last_roll`) i wpisu w historii zdarzeń (`log`) w `games.state` (`JSONB`). Poza zakresem pozostaje sprawdzanie warunku zwycięstwa (`status = finished`, `result = win`).

---

## Lista plików do utworzenia / modyfikacji

1. **`app/Domain/Game/Enums/DieFace.php`** *(nowy)*
   - Backed enum `enum DieFace: string` ze wszystkimi symbolami występującymi na kostkach:
     - `case Rabbit = 'rabbit';`
     - `case Sheep = 'sheep';`
     - `case Pig = 'pig';`
     - `case Cow = 'cow';`
     - `case Horse = 'horse';`
     - `case Fox = 'fox';`
     - `case Wolf = 'wolf';`
   - Metody pomocnicze:
     ```php
     public function toAnimal(): ?Animal // null dla Fox i Wolf
     public function label(): string // polskie etykiety: Królik, Owca, Świnia, Krowa, Koń, Lis, Wilk
     /** @return list<self> */
     public static function greenDieFaces(): array // 6x Rabbit, 3x Sheep, 1x Pig, 1x Cow, 1x Wolf (łącznie 12)
     /** @return list<self> */
     public static function redDieFaces(): array // 6x Rabbit, 2x Sheep, 2x Pig, 1x Horse, 1x Fox (łącznie 12)
     ```

2. **`app/Domain/Game/Contracts/DiceRoller.php`** *(nowy)*
   - Prosty interfejs umożliwiający deterministyczną podmianę losowania w testach PHPUnit:
     ```php
     interface DiceRoller
     {
         /** @return array{green: DieFace, red: DieFace} */
         public function roll(): array;
     }
     ```
   - Domyślna implementacja `app/Domain/Game/Services/RandomDiceRoller.php` *(nowy)* używająca `random_int(0, 11)` na `DieFace::greenDieFaces()` i `DieFace::redDieFaces()` (rejestrowana w kontenerze lub tworzona jako domyślny fallback w `RollService`).

3. **`app/Domain/Game/DTO/GameState.php`** *(modyfikacja)*
   - Dodanie lekkich metod dostępowych dla `last_roll` i `log` (klucz `log` jest już zachowywany przez `$extra`):
     ```php
     /** @param array{green: string, red: string, seat: int, turn: int} $lastRoll */
     public function setLastRoll(array $lastRoll): void

     /** @param array<string, mixed> $entry */
     public function appendLog(array $entry): void

     /** @return list<array<string, mixed>> */
     public function log(): array
     ```

4. **`app/Domain/Game/Services/RollService.php`** *(nowy)*
   - Główny serwis domenowy fazy rzutu:
     ```php
     public function __construct(
         private readonly DiceRoller $diceRoller = new RandomDiceRoller(),
     ) {}

     /**
      * Execute a roll for the given game and player inside a DB transaction with lockForUpdate().
      *
      * @param  array{green: DieFace, red: DieFace}|null  $forcedRoll
      * @return array{green: DieFace, red: DieFace, gains: array<string, int>, losses: array<string, int>, dogs_used: array<string, int>, summary: string}
      */
     public function roll(Game $game, GamePlayer $player, ?array $forcedRoll = null): array
     ```
   - Wydzielone małe metody prywatne:
     - `ensureCanRoll(Game $game, GamePlayer $player): void` — sprawdza `status === GameStatus::InProgress`, `phase === TurnPhase::Roll`, `current_seat === $player->seat`, `result === null`; rzuca `CannotAdvancePhaseException` (lub `InvalidPhaseException` dziedziczący po `\DomainException`).
     - `applyBreeding(GameState $state, int $seat, DieFace $green, DieFace $red): array` — dla każdego gatunku hodowlanego, którego symbol wypadł przynajmniej raz na kościach (`$rolledCount > 0`), wylicza `intdiv($state->herdCount($seat, $animal) + $rolledCount, 2)` i wywołuje `$state->transferFromBank($seat, $animal, $amount, allowPartial: true)`.
     - `applyPredators(GameState $state, int $seat, DieFace $green, DieFace $red): array` — niezależnie obsługuje:
       - **Lis (`$red === DieFace::Fox`):** gdy `small_dog >= 1` → `transferToBank($seat, Animal::SmallDog, 1)`; w przeciwnym razie redukuje `rabbit` do `min(1, $currentRabbits)` (nadwyżkę zwraca przez `transferToBank`).
       - **Wilk (`$green === DieFace::Wolf`):** gdy `big_dog >= 1` → `transferToBank($seat, Animal::BigDog, 1)`; w przeciwnym razie zwraca do banku `sheep`, `pig`, `cow` *(oraz `rabbit` — patrz sekcja „Niejasności / Pytania przed startem”!)*.
     - `buildSummary(...)` — generuje czytelny polski opis przebiegu rzutu (wylosowane symbole, przychówek, obrona psami, straty).
   - **Uwaga o kolejności (`breeding` vs `predators`):** przed implementacją należy rozstrzygnąć konflikt między opisem SUP-22 a `.agent/rules/laravel-flock-and-roll-rules.md` (szczegóły w sekcji na końcu dokumentu).

5. **`app/Domain/Game/Phases/RollPhaseHandler.php`** *(modyfikacja)*
   - Zastąpienie obecnego stubu wstrzyknięciem `RollService`:
     ```php
     public function __construct(
         private readonly GameModeStrategyResolver $strategyResolver,
         private readonly RollService $rollService,
     ) {}
     ```
   - W `handle(Game $game, GamePlayer $player, array $payload = []): void`:
     - wywołanie `$this->rollService->roll($game, $player);` (wspólna transakcja z `AdvancePhaseAction` — w Laravelu zagnieżdżone `DB::transaction()` używa savepointa; alternatywnie `RollPhaseHandler` przekazuje już zablokowaną grę),
     - wywołanie `$strategy = $this->strategyResolver->resolve($game->mode); $strategy->endTurn($game, $player);`.

6. **`resources/views/pages/games/⚡show.blade.php`** *(modyfikacja)*
   - Aktualizacja `formatRollSymbol(string $symbol): string` do użycia `DieFace::tryFrom($symbol)?->label() ?? $symbol`, aby panel ostatniego rzutu poprawnie wyświetlał wszystkie 7 symboli (`Królik`, `Owca`, `Świnia`, `Krowa`, `Koń`, `Lis`, `Wilk`).

7. **`app/Domain/Game/Exceptions/CannotAdvancePhaseException.php`** *(modyfikacja — minimalna)*
   - Dodanie fabryki statycznej `forPhase(TurnPhase $expected, TurnPhase $actual): self`, aby `RollService` mógł rzucić spójny wyjątek domenowy, gdy `phase !== TurnPhase::Roll`.

8. **Testy (PHPUnit 12 — zgodnie z konwencją repozytorium)**
   - `tests/Unit/Domain/Game/DieFaceTest.php` *(nowy)*
   - `tests/Unit/Domain/Game/RollServiceTest.php` *(nowy)*
   - `tests/Feature/Game/TurnLoopTest.php` *(modyfikacja — podmiana `DiceRoller` w kontenerze na deterministyczny fake i sprawdzenie `last_roll`, mutacji stada/banku oraz wpisu `state['log']`)*

---

## Wpływ na bazę danych i współbieżność

- **Migracje:** Nie wymagane — kolumna `games.state` (`JSONB`) już istnieje.
- **Transakcje i blokady:**
  - `RollService::roll()` wykonuje całą operację wewnątrz `DB::transaction()` z `Game::query()->whereKey($game->id)->lockForUpdate()->firstOrFail()`, sprawdza warunki (`status`, `phase`, `current_seat`, `result`), mutuje `GameState` i zapisuje `games.state`.
  - Przy wywołaniu przez `AdvancePhaseAction` zewnętrzna transakcja z `lockForUpdate()` już obowiązuje; wewnętrzny `DB::transaction()` działa bezpiecznie jako savepoint w PostgreSQL.
- **Struktura `games.state` (`JSONB`):**
  - Klucz `last_roll` zachowuje istniejący format (`green`, `red`, `seat`, `turn`) używany przez `⚡show.blade.php` i `TurnLoopTest`.
  - Nowy klucz `log` przechowuje listę zdarzeń:
    ```json
    {
      "last_roll": {
        "green": "rabbit",
        "red": "fox",
        "seat": 1,
        "turn": 1
      },
      "bank": { "...": "..." },
      "seats": { "1": { "...": "..." } },
      "log": [
        {
          "turn": 1,
          "seat": 1,
          "type": "roll",
          "green": "rabbit",
          "red": "fox",
          "gains": { "rabbit": 0 },
          "losses": { "rabbit": 0 },
          "dogs_used": { "small_dog": 1 },
          "summary": "Tura 1 (Miejsce 1): Rzut — Królik / Lis. ..."
        }
      ]
    }
    ```

---

## Plan testów w PHPUnit (Checklist przypadków brzegowych)

> Uwaga: repozytorium używa **PHPUnit 12** (`Tests\TestCase`, `RefreshDatabase`, metody `test_...()`), uruchamianego na PostgreSQL (`flock_and_roll_test`), mimo wzmianki o Pest w treści zadania SUP-22.

### `tests/Unit/Domain/Game/DieFaceTest.php`
- [ ] `test_green_die_has_exact_twelve_face_distribution()` — 6× `rabbit`, 3× `sheep`, 1× `pig`, 1× `cow`, 1× `wolf`.
- [ ] `test_red_die_has_exact_twelve_face_distribution()` — 6× `rabbit`, 2× `sheep`, 2× `pig`, 1× `horse`, 1× `fox`.
- [ ] `test_die_faces_have_polish_labels_and_animal_mapping()` — `toAnimal()` zwraca `null` dla `Fox`/`Wolf` i właściwy `Animal` dla pozostałych; każda ścianka ma niepustą polską etykietę.

### `tests/Unit/Domain/Game/RollServiceTest.php`
- [ ] `test_breeding_single_species_and_matching_pair_respects_floor_formula()` — weryfikuje `intdiv($owned + $rolled, 2)` dla:
  - 1 królik + 1 wyrzucony królik → +1 (razem 2),
  - 1 królik + 2 wyrzucone króliki (para na obu kostkach) → +1 (razem 2),
  - 0 owiec + 1 wyrzucona owca → +0,
  - 3 świnie + 1 wyrzucona świnia → +2 (razem 5).
- [ ] `test_breeding_caps_gain_at_remaining_bank_pool()` — np. gracz ma 5 królików, wyrzuca 2 króliki (przychów 3), a w banku zostały 2 → pobiera 2 (bank = 0, gracz = 7); przy 0 w banku przychów wynosi 0.
- [ ] `test_fox_attack_consumes_small_dog_and_protects_rabbits()` — 1 `small_dog` wraca do banku, króliki pozostają nietknięte.
- [ ] `test_fox_attack_without_small_dog_reduces_rabbits_to_one_and_keeps_zero_at_zero()` — np. 5 królików → 1 (4 wracają do banku); 1 królik → 1; 0 królików → 0.
- [ ] `test_wolf_attack_consumes_big_dog_and_protects_entire_herd()` — 1 `big_dog` wraca do banku, całe stado nietknięte.
- [ ] `test_wolf_attack_without_big_dog_resets_vulnerable_species_and_protects_horse_and_small_dog()` — `sheep`, `pig`, `cow` wracają do banku; `horse` i `small_dog` zostają *(zachowanie dla `rabbit` zgodne z odpowiedzią na pytanie #2 poniżej)*.
- [ ] `test_simultaneous_wolf_and_fox_resolve_independently_with_and_without_dogs()` — kombinacje: oba psy, tylko mały pies, tylko duży pies, brak psów.
- [ ] `test_roll_order_between_breeding_and_predators()` — test z `green: rabbit, red: fox` oraz odpowiednim stanem królików (np. 4 króliki, 0 małych psów) jednoznacznie weryfikujący uzgodnioną kolejność (patrz pytanie #1).
- [ ] `test_roll_rejects_invalid_status_phase_seat_and_finished_player()` — wszystkie nieaktywne statusy (`Waiting`, `Finished`, `Abandoned`), faza `Trade`, `current_seat !== player->seat`, `player->result !== null`.
- [ ] `test_roll_records_last_roll_and_appends_log_entry_preserving_total_animal_pool()` — sprawdza `last_roll`, wpis w `log` oraz inwariant `bank + sum(seats) === bankLimit()` dla wszystkich 7 gatunków po każdym scenariuszu.

### `tests/Feature/Game/TurnLoopTest.php`
- [ ] Aktualizacja `test_single_player_completes_full_turn_loop_and_advances_turn_count()` — podmiana `DiceRoller` w kontenerze (`$this->app->instance(DiceRoller::class, ...)`), weryfikacja pełnego przejścia `Trade -> Roll -> Trade (tura 2)`, `last_roll`, zmian w `bank`/`seats` i obecności wpisu w `state['log']`.
- [ ] Sprawdzenie wyświetlania wszystkich symboli kostek (w tym `Lis` i `Wilk`) w panelu `last-roll-panel`.

---

## Rozstrzygnięte decyzje (potwierdzone przed implementacją)

1. **Kolejność drapieżników względem rozmnażania:** rozmnażanie **PRZED** atakami drapieżników — zgodnie z opisem zadania **SUP-22** (np. 4 króliki + rzut `rabbit / fox` bez małego psa → rozmnażanie do 6, potem lis redukuje do **1**).
2. **Atak Wilka na króliki (`rabbit`) bez Dużego Psa:** Wilk zabiera tylko `sheep`, `pig`, `cow`; **`rabbit`, `horse` i `small_dog` są bezpieczne** — zgodnie z opisem zadania **SUP-22**.

*(Drobne uwagi informacyjne: w `last_roll` zachowujemy istniejące klucze `green`/`red` zamiast `green_die`/`red_die`, aby nie łamać `⚡show.blade.php`; testy piszemy w PHPUnit 12, nie Pest, zgodnie z `composer.json`.)*

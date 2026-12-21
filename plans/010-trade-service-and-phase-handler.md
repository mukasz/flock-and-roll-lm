# Plan 010: Implementacja logiki fazy handlu i wymian z bankiem (`TradeService` / `TradePhaseHandler`)

- **Zadanie Linear:** [SUP-23](https://linear.app/superfarmer-lite-lm/issue/SUP-23/implementacja-logiki-fazy-handlu-i-wymian-z-bankiem-tradeservice) — *Implementacja logiki fazy handlu i wymian z bankiem (TradeService / TradePhaseHandler)*
- **Branch:** `sup-23`
- **Atomowość PR:** Tak — 1 mały, spójny PR (2 nowe klasy domenowe + aktualizacja `TradePhaseHandler` + testy PHPUnit). Warstwa UI (formularz wymiany na planszy i walidacja HTTP w `FormRequest`) pozostaje osobnym zadaniem.

---

## Cel i zakres

Implementacja kompletnej logiki fazy `trade` w `app/Domain/Game/Services/TradeService.php` oraz podpięcie jej pod `app/Domain/Game/Phases/TradePhaseHandler.php`: transakcyjna wymiana zwierząt z bankiem (scalanie i rozmienianie z walidacją równej wartości w królikach, stanu stada gracza oraz limitów puli banku), obsługa pominięcia handlu, przejście fazy `trade -> roll` oraz dopisanie wpisu do `games.state['log']`.

---

## Lista plików do utworzenia / modyfikacji

1. **`app/Domain/Game/Exceptions/InvalidTradeException.php`** *(nowy)*
   - Wyjątek domenowy dziedziczący po `\DomainException` z fabrykami statycznymi (zgodnie z konwencją `app/Domain/Game/Exceptions/`):
     ```php
     public static function emptyTrade(): self
     public static function invalidPayload(): self
     public static function invalidAnimal(string $animal): self
     public static function invalidQuantity(string $animal, mixed $quantity): self
     public static function overlappingSpecies(Animal $animal): self
     public static function unbalanced(int $givenValue, int $receivedValue): self
     ```

2. **`app/Domain/Game/Services/TradeService.php`** *(nowy)*
   - Wykorzystuje istniejące: `Animal::rabbitValue()` (1, 6, 12, 36, 72, 6, 36), `GameState::transferToBank()`, `GameState::transferFromBank(..., allowPartial: false)`, `GameState::appendLog()`, `InsufficientAnimalsException` oraz `CannotAdvancePhaseException`.
   - Publiczne metody:
     ```php
     /**
      * Execute a bank trade inside a DB transaction with lockForUpdate() and advance phase to roll.
      *
      * @param  array<string, int>  $give
      * @param  array<string, int>  $receive
      * @return array{
      *     skipped: bool,
      *     give: array<string, int>,
      *     receive: array<string, int>,
      *     summary: string
      * }
      *
      * @throws CannotAdvancePhaseException
      * @throws InvalidTradeException
      * @throws InsufficientAnimalsException
      */
     public function trade(Game $game, GamePlayer $player, array $give, array $receive): array

     /**
      * Skip the trade phase inside a DB transaction with lockForUpdate() and advance phase to roll.
      *
      * @return array{
      *     skipped: bool,
      *     give: array<string, int>,
      *     receive: array<string, int>,
      *     summary: string
      * }
      *
      * @throws CannotAdvancePhaseException
      */
     public function skip(Game $game, GamePlayer $player): array
     ```
   - Wydzielone małe metody prywatne:
     - `lockGame(int $gameId): Game` i `findPlayer(Game $game, int $playerId): GamePlayer` (spójnie z `RollService`).
     - `ensureCanTrade(Game $game, GamePlayer $player): void` — kolejność walidacji: `status === GameStatus::InProgress`, `player->result === null`, `current_seat === $player->seat`, `phase === TurnPhase::Trade` (w przeciwnym razie `CannotAdvancePhaseException`).
     - `normalizeSide(array $items): array` — weryfikuje klucze przez `Animal::tryFrom(...)`, odrzuca niepoprawne typy/wartości ujemne/0 (ignoruje lub odrzuca; zalecane odrzucenie `< 0` i non-int, a odrzucenie pustej mapy po odfiltrowaniu zer).
     - `assertNoOverlap(array $give, array $receive): void` — odrzuca sytuację, gdy ten sam gatunek występuje jednocześnie po stronie oddawanej i otrzymywanej (`InvalidTradeException::overlappingSpecies()`).
     - `calculateRabbitValue(array $items): int` — sumuje `$count * Animal::from($key)->rabbitValue()` i weryfikuje dokładny bilans `$givenValue === $receivedValue` (`InvalidTradeException::unbalanced()`).
     - `assertAvailability(GameState $state, int $seat, array $give, array $receive): void` — przed jakąkolwiek mutacją sprawdza:
       1. czy gracz ma `>= $amount` każdego gatunku z `$give` (`InsufficientAnimalsException::inHerd()`),
       2. czy bank ma `>= $amount` każdego gatunku z `$receive` (`InsufficientAnimalsException::inBank()`).
     - `applyTrade(GameState $state, int $seat, array $give, array $receive): void` — atomowo wywołuje `transferToBank` dla `$give` i `transferFromBank(..., allowPartial: false)` dla `$receive`.
     - `buildTradeSummary(int $turn, int $seat, array $give, array $receive): string` oraz `buildSkipSummary(int $turn, int $seat): string` — czytelne polskie wpisy z użyciem `Animal::label()`.

3. **`app/Domain/Game/Phases/TradePhaseHandler.php`** *(modyfikacja)*
   - Zastąpienie stubu wstrzyknięciem `TradeService`:
     ```php
     public function __construct(
         private readonly TradeService $tradeService,
     ) {}

     /** @param array<string, mixed> $payload */
     public function handle(Game $game, GamePlayer $player, array $payload = []): void
     ```
   - Logika delegacji w `handle()`:
     - Gdy `$payload === []` lub `(($payload['skip'] ?? false) === true && ! array_key_exists('give', $payload) && ! array_key_exists('receive', $payload))` → wywołuje `$this->tradeService->skip($game, $player)`.
     - W przeciwnym razie waliduje, że `give` i `receive` (jeśli podane) są tablicami (`InvalidTradeException::invalidPayload()`), i wywołuje `$this->tradeService->trade($game, $player, $give, $receive)`.

4. **Testy (PHPUnit 12 na PostgreSQL `flock_and_roll_test`)**
   - `tests/Unit/Domain/Game/TradeServiceTest.php` *(nowy)*
   - `tests/Feature/Game/TurnLoopTest.php` *(modyfikacja — sprawdzenie, że pominięcie handlu w `trade -> roll` zapisuje wpis `trade_skip` w `games.state['log']`, oraz przypadek wywołania `AdvancePhaseAction` z poprawnym payloadem wymiany)*

---

## Wpływ na bazę danych i współbieżność

- **Migracje:** Nie wymagane — kolumny `games.phase` i `games.state` (`JSONB`) już istnieją.
- **Transakcje i blokady:**
  - Zarówno `TradeService::trade()`, jak i `TradeService::skip()` wykonują całą operację wewnątrz `DB::transaction()` z `Game::query()->whereKey($game->id)->lockForUpdate()->firstOrFail()`.
  - Przy wywołaniu przez `AdvancePhaseAction` (która już otwiera transakcję z `lockForUpdate()`), wewnętrzny `DB::transaction()` działa bezpiecznie jako savepoint w PostgreSQL.
  - Maksymalnie jedna wymiana na turę jest wymuszona atomowo: po wykonaniu wymiany lub jej pominięciu `games.phase` zmienia się z `trade` na `roll` wewnątrz tej samej transakcji.
- **Struktura `games.state` (`JSONB`):**
  - Aktualizowane są `bank` i `seats.{seat}` (suma wszystkich 7 gatunków w `bank + sum(seats)` pozostaje równa `Animal::bankLimit()`).
  - Do `games.state['log']` dopisywany jest wpis:
    - wymiana:
      ```json
      {
        "turn": 1,
        "seat": 1,
        "type": "trade",
        "give": { "rabbit": 6 },
        "receive": { "sheep": 1 },
        "summary": "Tura 1 (Miejsce 1): Wymiana — oddano: 6× Królik; otrzymano: 1× Owca."
      }
      ```
    - pominięcie:
      ```json
      {
        "turn": 1,
        "seat": 1,
        "type": "trade_skip",
        "summary": "Tura 1 (Miejsce 1): Pominięto fazę handlu."
      }
      ```

---

## Plan testów w PHPUnit (Checklist przypadków brzegowych)

> Uwaga: repozytorium używa **PHPUnit 12** (`Tests\TestCase`, `RefreshDatabase`, metody `test_...()`), uruchamianego na PostgreSQL (`flock_and_roll_test`).

### `tests/Unit/Domain/Game/TradeServiceTest.php`
- [ ] `test_upgrade_trade_moves_animals_between_herd_and_bank_and_advances_phase()` — scalanie (np. `6 rabbit -> 1 sheep`, `2 sheep -> 1 pig`, `3 pig -> 1 cow`, `2 cow -> 1 horse`, `1 sheep -> 1 small_dog`, `1 cow -> 1 big_dog`), zmiana `phase` na `TurnPhase::Roll`, zachowanie sumy puli zwierząt.
- [ ] `test_downgrade_trade_splits_higher_animal_into_multiple_lower_animals()` — rozmienianie (np. `1 cow -> 2 pig + 1 sheep + 6 rabbit`), zmiana `phase` na `TurnPhase::Roll`, zachowanie sumy puli zwierząt.
- [ ] `test_skip_trade_leaves_herd_and_bank_unchanged_logs_event_and_advances_phase()` — pominięcie handlu nie zmienia `bank` ani `seats`, dopisuje wpis `trade_skip` do `log` i ustawia `phase = roll`.
- [ ] `test_unbalanced_trade_is_rejected_without_mutating_state()` — próba wymiany z niedopłatą lub nadpłatą (np. `5 rabbit -> 1 sheep`, `7 rabbit -> 1 sheep`) rzuca `InvalidTradeException`, nie zmienia `bank`, `seats`, `log` ani `phase`.
- [ ] `test_empty_or_invalid_trade_payload_is_rejected()` — puste `give`/`receive`, nieznany gatunek, ujemna lub niecałkowita liczba sztuk, ten sam gatunek po obu stronach wymiany.
- [ ] `test_trade_is_rejected_when_player_lacks_offered_animals()` — rzuca `InsufficientAnimalsException`, brak mutacji stanu i fazy.
- [ ] `test_trade_is_rejected_when_bank_lacks_requested_animals()` — próba pobrania gatunku w liczbie większej niż stan banku rzuca `InsufficientAnimalsException`; ani bank, ani stado gracza, ani faza, ani log nie ulegają zmianie.
- [ ] `test_trade_and_skip_reject_invalid_status_phase_seat_and_finished_player()` — wszystkie nieaktywne statusy (`Waiting`, `Finished`, `Abandoned`), faza `Roll`, `current_seat !== player->seat`, `player->result !== null` (rzucają `CannotAdvancePhaseException`).
- [ ] `test_only_one_trade_is_allowed_per_turn()` — po udanej wymianie ponowne wywołanie `trade()` w tej samej turze rzuca `CannotAdvancePhaseException` (faza to już `roll`).
- [ ] `test_trade_appends_structured_polish_log_entry_preserving_existing_log()` — zachowuje wcześniejsze wpisy `log` i dopisuje nowy wpis typu `trade`.

### `tests/Feature/Game/TurnLoopTest.php`
- [ ] Aktualizacja `test_single_player_completes_full_turn_loop_and_advances_turn_count()` — sprawdzenie, że przejście przez pustą fazę `trade` dopisuje wpis `trade_skip`, a po rzucie w `log` znajdują się oba wpisy (`trade_skip` i `roll`).
- [ ] Nowy test `test_advance_phase_executes_valid_trade_payload_and_advances_to_roll()` — wywołanie `AdvancePhaseAction` z poprawnym payloadem `['give' => ['rabbit' => 6], 'receive' => ['sheep' => 1]]` aktualizuje stado/bank, loguje `trade` i przechodzi do `TurnPhase::Roll`.

---

## Niejasności / Decyzje do potwierdzenia (opcjonalnie)

1. **Ten sam gatunek po obu stronach wymiany:** Plan zakłada odrzucenie wymiany zawierającej ten sam gatunek w `give` i `receive` (`InvalidTradeException::overlappingSpecies()`), aby uniemożliwić jałowe wymiany (np. `1 rabbit -> 1 rabbit`).
2. **Wyjątki i `GameController::action()`:** Obecnie `GameController::action()` przekazuje pustą tablicę `[]` (więc istniejący przycisk UI nadal działa jako pominięcie handlu). Czy w tym samym PR zostawić `GameController` bez zmian (a formularz wymiany i `FormRequest` zrobić w osobnym zadaniu UI)? *(Rekomendowane: tak — zachowuje atomowość PR zgodną z etykietą `backend` w SUP-23.)*

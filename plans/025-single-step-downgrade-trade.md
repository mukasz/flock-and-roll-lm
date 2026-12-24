# Plan 025: Ograniczenie rozmieniania zwierząt w dół wyłącznie o jeden poziom

- **Zadanie Linear:** [SUP-46](https://linear.app/superfarmer-lite-lm/issue/SUP-46/ograniczyc-rozmienianie-zwierzat-w-dol-wylacznie-o-jeden-poziom)
- **Branch:** `sup-46`

## Cel i zakres

Ograniczenie rozmieniania zwierząt hodowlanych w dół wyłącznie do dokładnych par `1 szt. → jeden poziom niżej` (`1× Koń → 2× Krowa`, `1× Krowa → 3× Świnia`, `1× Świnia → 2× Owca`, `1× Owca → 6× Królik`), bez wielokrotności i bez mieszanych kombinacji gatunków. Wymiany w górę, psy stróżujące (`Mały pies`, `Duży pies`) oraz lista `QUICK_TRADES` pozostają bez zmian.

## Ocena rozmiaru (atomowość PR)

Zmiana obejmuje **4 pliki produkcyjne** i **4 pliki testowe** — mieści się w jednym małym, atomowym Pull Requeście.

## Reguła domenowa (jedno źródło prawdy)

Dla wymian zawierających **wyłącznie zwierzęta hodowlane** (żaden gatunek ze zbioru `Animal::guardDogs()` nie występuje po żadnej stronie):
- Ponieważ `assertNoOverlap()` wyklucza wspólne gatunki po obu stronach, a wartości `rabbitValue()` pięciu gatunków hodowlanych są ściśle rosnące (`1 < 6 < 12 < 36 < 72`), wymiana jest **rozmienieniem w dół** wtedy i tylko wtedy, gdy `maxGiveValue > maxReceiveValue`.
- Dla takiej wymiany muszą zachodzić jednocześnie:
  1. `count($give) === 1` oraz `count($receive) === 1`,
  2. oddawana liczba sztuk wynosi dokładnie `1`,
  3. `$giveAnimal->downgradeTarget()` zwraca `['animal' => $receiveAnimal, 'count' => $receiveCount]`.
- Jeśli wymiana zawiera `SmallDog` lub `BigDog` po którejkolwiek stronie, reguła rozmieniania w dół nie jest stosowana (obowiązuje wyłącznie dotychczasowy `assertBalanced()`).
- Jeśli `maxGiveValue < maxReceiveValue` (wymiana w górę), obowiązują dotychczasowe zasady bez zmian.

## Lista plików do modyfikacji

1. **`app/Domain/Game/Enums/Animal.php`**
   - Dodać metodę:
     ```php
     /**
      * Get the single-step downgrade rule for farm animals (1x self -> count x target).
      *
      * @return array{animal: self, count: int}|null
      */
     public function downgradeTarget(): ?array
     ```
     Mapowanie:
     - `Animal::Horse` → `['animal' => Animal::Cow, 'count' => 2]`
     - `Animal::Cow` → `['animal' => Animal::Pig, 'count' => 3]`
     - `Animal::Pig` → `['animal' => Animal::Sheep, 'count' => 2]`
     - `Animal::Sheep` → `['animal' => Animal::Rabbit, 'count' => 6]`
     - pozostałe (`Rabbit`, `SmallDog`, `BigDog`) → `null`

2. **`app/Domain/Game/Exceptions/InvalidTradeException.php`**
   - Dodać fabrykę statyczną:
     ```php
     public static function invalidDowngrade(): self
     ```
     Zwracającą czytelny polski komunikat:
     `'Rozmienienie w dół jest dozwolone tylko o jeden poziom dla 1 szt.: 1× Koń → 2× Krowa, 1× Krowa → 3× Świnia, 1× Świnia → 2× Owca lub 1× Owca → 6× Królik.'`

3. **`app/Domain/Game/Services/TradeService.php`**
   - W metodzie `trade()` wywołać `$this->assertValidDowngrade($normalizedGive, $normalizedReceive);` bezpośrednio po `$this->assertBalanced(...)` i przed `$this->assertAvailability(...)`.
   - Dodać prywatne metody pomocnicze:
     - `private function assertValidDowngrade(array $give, array $receive): void`
     - `private function involvesGuardDog(array $give, array $receive): bool`
     - `private function maxRabbitValue(array $items): int`
   - Zachować `QUICK_TRADES` bez zmian (bez dodawania ofert rozmieniania w dół).
   - Zachować istniejącą obsługę `InvalidTradeException` w `TradePhaseHandler` / kontrolerze / Livewire (błąd nie mutuje stanu gry ani fazy).

4. **`resources/views/pages/games/⚡show.blade.php`**
   - Dodać lekkie helpery widoku delegujące do enumów (zero duplikacji reguł w JS):
     - `public function animalDowngradeRules(): array` — zwraca mapę `[animalValue => ['animal' => targetValue, 'count' => count]]` zbudowaną z `Animal::cases()` i `downgradeTarget()`.
     - `public function guardDogValues(): array` — zwraca `array_map(fn (Animal $d): string => $d->value, Animal::guardDogs())`.
   - W komponencie Alpine.js dla `data-test="trade-form"`:
     - Przekazać `downgradeRules: @js($this->animalDowngradeRules())` oraz `guardDogs: @js($this->guardDogValues())`.
     - Dodać helpery `activeEntries(map)`, `involvesGuardDog()`, `maxValue(map)`, `isValidDowngrade()`, `hasInvalidDowngrade()`.
     - Zaktualizować `canSubmit()`, aby wymagało także `this.isValidDowngrade()`.
     - W pasku balansu (`data-test="trade-balance-bar"`) wyświetlić ostrzeżenie (`data-test="invalid-downgrade-warning"`, `x-show="hasInvalidDowngrade()"`, `x-cloak`) informujące po polsku, że rozmienienie w dół jest dozwolone wyłącznie o jeden poziom dla 1 szt.

5. **Testy do aktualizacji / rozszerzenia:**
   - `tests/Unit/Domain/Game/AnimalTest.php`
   - `tests/Unit/Domain/Game/TradeServiceTest.php`
   - `tests/Feature/Game/TurnLoopTest.php`
   - `tests/Feature/Game/GameBoardTest.php`

## Wpływ na bazę danych i współbieżność

- **Nowa migracja:** nie wymagana.
- **Zmiany w `games.state` (`JSONB`):** brak zmian struktury.
- **Transakcyjność i blokady:** `TradeService::trade()` już wykonuje całą operację (w tym walidację `assertValidDowngrade()`) wewnątrz `DB::transaction()` z pesymistyczną blokadą `lockForUpdate()`. Wyjątek `InvalidTradeException` przerywa transakcję bez modyfikacji stanu gry ani fazy tury.

## Plan testów w PHPUnit

### `tests/Unit/Domain/Game/AnimalTest.php`
- `test_downgrade_target_returns_single_step_farm_animal_rules()` — weryfikuje `downgradeTarget()` dla wszystkich 7 gatunków (`Horse`, `Cow`, `Pig`, `Sheep` zwracają poprawne pary; `Rabbit`, `SmallDog`, `BigDog` zwracają `null`).

### `tests/Unit/Domain/Game/TradeServiceTest.php`
- Zastąpić / zaktualizować `test_downgrade_trade_splits_higher_animal_into_multiple_lower_animals()` na test akceptujący wyłącznie 4 dozwolone pary:
  - `test_single_step_downgrade_trade_accepts_only_canonical_farm_pairs()` — sprawdza `1× Koń → 2× Krowa`, `1× Krowa → 3× Świnia`, `1× Świnia → 2× Owca`, `1× Owca → 6× Królik`, w tym przejście fazy do `Roll`, poprawne stany stada i banku oraz inwarianty puli.
- Dodać przypadki odrzucające (bez mutacji `games.state`, `phase` pozostaje `TurnPhase::Trade`, rzuca `InvalidTradeException` z komunikatem zawierającym `Rozmienienie w dół`):
  - `test_downgrade_trade_rejects_skipped_levels()` — np. `1× Krowa → 6× Owca`, `1× Krowa → 36× Królik`, `1× Koń → 6× Świnia`, `1× Świnia → 12× Królik`.
  - `test_downgrade_trade_rejects_mixed_lower_species()` — np. `1× Krowa → 2× Świnia + 1× Owca + 6× Królik`, `1× Koń → 1× Krowa + 3× Świnia`.
  - `test_downgrade_trade_rejects_multiple_units()` — np. `2× Krowa → 6× Świnia`, `2× Owca → 12× Królik`, `1× Krowa + 6× Królik → 3× Świnia + 1× Owca`.
- Dodać test regresji dla wymian w górę i psów stróżujących:
  - `test_multi_unit_and_mixed_upgrade_trades_remain_allowed()` — np. `2× Świnia + 1× Owca + 6× Królik → 1× Krowa` oraz `12× Królik → 2× Owca`.
  - `test_guard_dog_downgrade_remains_unchanged()` — np. `1× Duży pies → 3× Świnia` oraz `1× Koń → 2× Duży pies` przechodzą bez blokady regułą `assertValidDowngrade()`.
  - `test_quick_trades_do_not_contain_downgrade_offers()` — weryfikuje, że żadna oferta z `TradeService::QUICK_TRADES` nie jest rozmienieniem w dół.

### `tests/Feature/Game/TurnLoopTest.php`
- Zaktualizować `test_player_can_execute_upgrade_and_downgrade_trade_via_http()`, aby w kroku downgrade używał dozwolonego `1× Krowa → 3× Świnia` (zamiast `1× Krowa → 2× Świnia + 1× Owca + 6× Królik`).
- Dodać `test_disallowed_downgrade_trade_is_rejected_via_http_without_mutating_state()` — sprawdza przekierowanie z polskim komunikatem `session('error')` zawierającym `Rozmienienie w dół` dla kombinacji mieszanej, przeskoku poziomu i wielokrotności, oraz brak zmiany fazy i stanu.

### `tests/Feature/Game/GameBoardTest.php`
- Zaktualizować `test_board_executes_custom_trade_via_livewire_and_handles_domain_error()`:
  - zweryfikować, że `submitTrade(['cow' => 1], ['pig' => 2, 'sheep' => 1, 'rabbit' => 6])` ustawia `actionError` i nie zmienia fazy (`TurnPhase::Trade`) ani stada,
  - zweryfikować, że poprawne `submitTrade(['cow' => 1], ['pig' => 3])` przechodzi do `TurnPhase::Roll` i poprawnie aktualizuje stado.
- Zweryfikować, że widok formularza `trade-form` przekazuje metadane reguł rozmieniania (`downgradeRules`) oraz element komunikatu `invalid-downgrade-warning`.

### Uwaga dotycząca istniejących testów
- `TurnLoopTest::test_domain_trade_errors_redirect_with_polish_flash_error()` sprawdza brak w banku dla wymiany `1× horse → 2× big_dog`. Ponieważ `big_dog` jest psem stróżującym (poza zakresem zmiany), test ten zachowa swoje dotychczasowe działanie.

### Bramka weryfikacyjna
- `composer ci:check` (`pint --parallel --test`, `phpstan analyse`, `php artisan test` na PostgreSQL `flock_and_roll_test`).

## Niejasności / Pytania przed startem

Brak — wszystkie kryteria akceptacji i przypadki brzegowe są jednoznacznie określone w zadaniu SUP-46.

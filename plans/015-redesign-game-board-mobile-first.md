# Plan 015: Przeprojektowanie widoku gry (`show.blade.php`) – mobile-first, ikonki SVG, hybrydowe wymiany i brak przeładowań

- **Zadanie Linear:** [SUP-28](https://linear.app/superfarmer-lite-lm/issue/SUP-28/m3-04-przeprojektowanie-widoku-gry-showbladephp-mobile-first-ikonki) (`[M3-04]`)
- **Branch:** `sup-28`
- **Zakres PR:** 1 atomowy Pull Request (4 pliki produkcyjne + testy PHPUnit).

## Cel i zakres

Przebudowa `resources/views/pages/games/⚡show.blade.php` do układu mobile-first (`360–412 px`, `min-h-dvh`) z kompaktowym nagłówkiem, Bankiem w panelu/modalu, podziałem stada na **Hodowlę** (5 zwierząt) i **Ochronę** (2 psy) z ikonkami SVG (`viewBox="0 0 24 24"`), zawsze widocznym paskiem ostatniego rzutu nad strefą akcji oraz hybrydowym formularzem wymiany (szybkie wymiany + zwijana *Własna wymiana* z przyciskami `− / +` i live-balance w Alpine.js). Akcje `trade`, `skipTrade`, `roll` i `abandon` zostaną wyeksponowane jako metody Livewire SFC delegujące bezpośrednio do istniejących akcji domenowych (`AdvancePhaseAction`, `AbandonGameAction`) z blokadą `wire:loading.attr="disabled"` i zachowaniem `wire:key`, bez logiki gry w komponencie.

## Lista plików do utworzenia / modyfikacji

### 1. Modyfikacja: `app/Domain/Game/Enums/Animal.php`
Dodanie pomocniczych metod grupujących gatunki (aby nie powielać list gatunków w szablonie Blade):
- `public static function farmAnimals(): array` (`@return list<self>`) — zwraca `[Rabbit, Sheep, Pig, Cow, Horse]`.
- `public static function guardDogs(): array` (`@return list<self>`) — zwraca `[SmallDog, BigDog]`.
- `public function isGuardDog(): bool` — zwraca `true` dla `SmallDog` i `BigDog`.

### 2. Modyfikacja: `app/Domain/Game/Services/TradeService.php`
Dodanie czystej metody odczytu (bez mutacji stanu i bez transakcji) wyliczającej dostępne szybkie wymiany, aby cała logika przeliczników i limitów banku pozostała w `app/Domain/Game/`:
- `public const QUICK_TRADES = [...]` — 6 kanonicznych reguł w górę + psy:
  1. `6 × Rabbit → 1 × Sheep`
  2. `1 × Sheep → 1 × SmallDog`
  3. `2 × Sheep → 1 × Pig`
  4. `3 × Pig → 1 × Cow`
  5. `1 × Cow → 1 × BigDog`
  6. `2 × Cow → 1 × Horse`
- `public function availableQuickTrades(GameState $state, int $seat): array`
  - `@return list<array{id: string, give: array<string, int>, receive: array<string, int>, give_animal: Animal, give_count: int, receive_animal: Animal, receive_count: int}>`
  - Zwraca wyłącznie reguły, gdzie `$state->herdCount($seat, $giveAnimal) >= $giveCount` oraz `$state->bankCount($receiveAnimal) >= $receiveCount`.

### 3. Nowy plik: `resources/views/components/animal-icon.blade.php`
Komponent Blade renderujący inline SVG (`viewBox="0 0 24 24"`, `aria-hidden="true"`, klasy Tailwind przekazywane przez `$attributes`) dla wszystkich 7 gatunków z `Animal` oraz 2 drapieżników z `DieFace` (`fox`, `wolf` — jeśli obecne w paczce ikon; w przeciwnym razie spójny fallback SVG/ikona):
- Props: `@props(['name'])` (wartości `rabbit`, `sheep`, `pig`, `cow`, `horse`, `small_dog`, `big_dog`, oraz opcjonalnie `fox`, `wolf`).
- Źródłem grafik są pliki z załącznika zadania `SUP-28` (`ikony-zwierzat-svg-*.zip` / Google Drive `flock-and-roll/ikony-zwierzat-svg`).

### 4. Modyfikacja: `resources/views/pages/games/⚡show.blade.php`
**Część PHP (cienka warstwa Livewire SFC):**
- Zachowanie autoryzacji w `mount(Game $game): void` (`abort_unless($player instanceof GamePlayer, 403)`).
- Dodanie stanu dla komunikatów błędów w Livewire: `public ?string $actionError = null;` (czyszczonego przed każdą akcją).
- Dodanie helpera odczytu:
  - `public function availableQuickTrades(TradeService $tradeService): array` — deleguje do `$tradeService->availableQuickTrades($this->gameState(), $this->currentPlayer->seat)`.
  - `public function lastRollSummary(): ?string` — pobiera pole `summary` z ostatniego wpisu `'type' => 'roll'` w `$this->gameState()->log()` (dla spójności i starszych danych bez logu zwraca `null`, gdy brak).
  - `public function shouldPoll(): bool` — zwraca `false` w trybie `single`; przygotowane miejsce pod `$this->game->mode === GameMode::Pvp && $this->game->status === GameStatus::InProgress` w M4.
- Dodanie akcji Livewire SFC (bez przeładowania strony, delegujących wyłącznie do `app/Domain/Game/Actions/`):
  - `public function quickTrade(string $offerId, AdvancePhaseAction $action, TradeService $tradeService): void` — znajduje ofertę po `id` w `availableQuickTrades()`, wywołuje `$action->execute($this->game, $user, ['give' => ..., 'receive' => ...])`, łapie wyjątki domenowe (`CannotAdvancePhaseException|InvalidTradeException|InsufficientAnimalsException`) i ustawia `$this->actionError`, na końcu odświeża `$this->game`, `$this->currentPlayer` i czyści `$this->cachedGameState`.
  - `public function submitTrade(array $give, array $receive, AdvancePhaseAction $action): void` — normalizuje tablicę liczb całkowitych (`> 0`), wywołuje `$action->execute(...)`, obsługuje wyjątki domenowe tak jak wyżej i odświeża model.
  - `public function skipTrade(AdvancePhaseAction $action): void` — wywołuje `$action->execute($this->game, $user, ['skip' => true])` i odświeża model.
  - `public function roll(AdvancePhaseAction $action): void` — wywołuje `$action->execute($this->game, $user)` i odświeża model.
  - `public function abandon(AbandonGameAction $action): mixed` — wywołuje `$action->execute($this->game, $user)` i przekierowuje na `route('lobby')` z komunikatem flash `'Gra została opuszczona.'`.
- Usunięcie duplikatu modala zwycięstwa (obecnie występuje w dwóch miejscach: linie 160–209 oraz 422–471 w `show.blade.php`).

**Część Blade / Alpine.js (mobile-first `360–412 px`, `min-h-dvh`):**
- Kontener główny z `min-h-[calc(100dvh-4rem)]` (dopasowane do `<flux:header>` w `layouts/app/header.blade.php`), bez poziomego scrollowania (`overflow-x-hidden` tylko jako asekuracja, docelowo brak overflowu przez responsywne gridy), gotowy na warunkowy `wire:poll.2s.visible` gdy `$this->shouldPoll()`.
- **Kompaktowy pasek stanu partii** (zastępuje 3 duże karty Tryb/Tura/Faza):
  - kod partii, numer tury, badge fazy (`$game->phase->label()`), badge statusu.
  - przycisk **Bank** (`data-test="toggle-bank-button"`) otwierający `<flux:modal name="bank-panel">` (drawer/bottom-sheet na mobile, modal na desktopie) z `data-test="bank-panel"` i `data-test="bank-{{ $animal->value }}"`.
  - dyskretny przycisk **Opuść grę** (`data-test="open-abandon-game-modal"`) otwierający modal potwierdzenia `<flux:modal name="abandon-game">` z przyciskiem wywołującym `wire:click="abandon"` (lub formularz POST jako fallback).
- **Strefa przeciwnika (M4-ready):** komentarz / blok warunkowy `@if ($game->mode !== GameMode::Single)` ukryty domyślnie w trybie `single`.
- **Twoje stado** (`data-test="player-herd-panel"`):
  - Rząd **Hodowla** (`Animal::farmAnimals()`): siatka `grid-cols-5` (lub `grid-cols-3 sm:grid-cols-5` jeśli etykiety są ciasne na `360 px`), z `<x-animal-icon :name="$animal->value" />`, `wire:key="herd-{{ $animal->value }}"`, `data-test="player-herd-{{ $animal->value }}"`, wyraźny akcent wizualny (border/tło emerald/amber) gdy liczba `>= 1`.
  - Rząd **Ochrona** (`Animal::guardDogs()`): siatka `grid-cols-2`, z ikonką SVG, etykietą ochrony (`Lis` / `Wilk`) i akcentem gdy liczba `>= 1`.
- **Log ostatniego rzutu** (`data-test="last-roll-panel"`):
  - umieszczony tuż **nad** strefą akcji, widoczny również w fazie `trade` (jeśli `$lastRoll = $this->lastRoll()` nie jest `null`), bez historii ruchów.
  - wyświetla obie kostki (`wire:key="die-green"`, `wire:key="die-red"`), metadata `Tura X · Miejsce Y` oraz 1-linijkowe podsumowanie z `lastRollSummary()`.
- **Strefa akcji (`data-test="turn-action-panel"`) + Bottom Sticky Action Bar (`sticky bottom-0`):**
  - W fazie `trade`:
    - Lista **Szybkie wymiany** (wyłącznie dostępne oferty z `$this->availableQuickTrades(...)`), każda z przyciskiem `wire:click="quickTrade('{{ $offer['id'] }}')"` i `wire:loading.attr="disabled"`, `wire:key="quick-trade-{{ $offer['id'] }}"`.
    - Gdy brak dostępnych szybkich wymian (np. tura 1) i brak możliwości złożenia własnej wymiany: czytelny komunikat i wyraźny przycisk `Przejdź do rzutu` (`wire:click="skipTrade"`, `data-test="skip-trade-button"`).
    - Zwijana sekcja **Własna wymiana** (kontrolowana w Alpine.js `showCustomTrade: false`):
      - W sekcji **Oddajesz** wyświetlane są tylko zwierzęta posiadane (`>= 1`).
      - W sekcji **Otrzymujesz** wszystkie gatunki (z informacją o dostępności w banku).
      - Zamiast `<input type="number">` przyciski `−` / `+` o wysokości min. `40–44 px` (`min-h-11 min-w-11`).
      - **Live Balance Bar (Alpine.js):** liczy wartość obu stron w królikach (`rabbitValue()` przekazane z PHP enum `Animal`), aktywuje przycisk `Zatwierdź wymianę` (`data-test="confirm-trade-button"`) wyłącznie gdy obie strony są niepuste i równe; wysyłka przez `wire:click="submitTrade(give, receive)"` z `wire:loading.attr="disabled"`.
    - Sticky bottom bar z `Pomiń wymianę` / `Przejdź do rzutu` (`data-test="skip-trade-button"`).
  - W fazie `roll`:
    - Sticky bottom bar z głównym przyciskiem `Rzuć kośćmi` (`wire:click="roll"`, `data-test="roll-dice-button"`, `wire:loading.attr="disabled"`) oraz lekkim wskaźnikiem ładowania (`wire:loading`).
- **Zachowanie tras HTTP i `GameController`:** istniejące trasy `POST games/{game:code}/action` i `POST games/{game:code}/abandon` pozostają bez zmian, dzięki czemu obecne testy HTTP i kontrakt PRG nadal działają.

### 5. Testy do dodania / aktualizacji
- `tests/Unit/Domain/Game/AnimalTest.php` — testy dla `farmAnimals()`, `guardDogs()`, `isGuardDog()`.
- `tests/Unit/Domain/Game/TradeServiceTest.php` — testy dla `availableQuickTrades()`.
- `tests/Feature/Game/GameBoardTest.php` (nowy) — testy Livewire (`Livewire::actingAs($user)->test('pages::games.show', ['game' => $game])`) oraz renderu widoku `games.show`.
- Weryfikacja i aktualizacja asercji w `tests/Feature/Game/AbandonGameTest.php` (linia 162: zmiana z `route('games.abandon', $game)` na `wire:click="abandon"`), a także sprawdzenie `tests/Feature/Game/TurnLoopTest.php` i `tests/Feature/Game/WinConditionTest.php`.

## Wpływ na bazę danych i współbieżność

- **Migracje:** Brak nowych migracji.
- **Struktura `games.state` (`JSONB`):** Brak zmian w strukturze. `lastRollSummary()` korzysta z istniejącego pola `summary` zapisywanego przez `RollService` w `games.state['log']`.
- **Transakcyjność i blokady:** Akcje Livewire (`quickTrade`, `submitTrade`, `skipTrade`, `roll`, `abandon`) wywołują bezpośrednio `AdvancePhaseAction` i `AbandonGameAction`, które wykonują całą mutację wewnątrz `DB::transaction()` z `lockForUpdate()`. Komponent nie modyfikuje `games.state` bezpośrednio.

## Plan testów w PHPUnit (Checklist przypadków brzegowych)

Uwaga: repozytorium używa **PHPUnit 12** (`Tests\TestCase`, `public function test_...(): void`) na PostgreSQL (`flock_and_roll_test`), nie Pest.

### Unit (`tests/Unit/Domain/Game/`)
- [ ] `test_farm_animals_and_guard_dogs_partition_all_species()` — brak duplikatów i pokrycie wszystkich 7 przypadków `Animal`.
- [ ] `test_available_quick_trades_returns_empty_for_initial_herd()` — gracz z 1 królikiem nie ma żadnej szybkiej wymiany.
- [ ] `test_available_quick_trades_returns_only_affordable_and_in_stock_offers()` — 6 królików i 2 owce zwracają odpowiednie oferty, ale wyzerowany bank (np. `small_dog = 0` lub `sheep = 0`) ukrywa niedostępną ofertę.

### Feature (`tests/Feature/Game/GameBoardTest.php`)
- [ ] `test_board_splits_herd_into_farming_and_guard_sections_with_svg_icons()` — obecność obu sekcji, 7 `data-test="player-herd-*"` i SVG z `viewBox="0 0 24 24"`.
- [ ] `test_board_shows_empty_trade_state_with_skip_button_on_turn_one()` — brak szybkich wymian, widoczny przycisk `Przejdź do rzutu` (`skip-trade-button`).
- [ ] `test_board_shows_only_available_quick_trades_and_hides_zero_counts_in_give()` — gdy gracz ma np. 6 królików i 0 krów, widać ofertę `6 Królików → 1 Owca`, brak ofert za krowy/owce, a w *Oddajesz* ukryte są gatunki z liczbą 0.
- [ ] `test_board_executes_quick_trade_via_livewire_and_updates_phase()` — kliknięcie `quickTrade` zmienia fazę na `Roll`, aktualizuje stado i bank bez redirectu.
- [ ] `test_board_executes_custom_trade_via_livewire_and_handles_domain_error()` — poprawna wymiana (w tym rozmiana w dół) przechodzi do `Roll`; błędna wymiana (np. nierówny bilans / pusty bank) nie zmienia DB i pokazuje błąd.
- [ ] `test_board_executes_skip_trade_and_roll_via_livewire()` — `skipTrade` przechodzi do `Roll`, `roll` aktualizuje stado, `last_roll`, log i zwiększa `turn_count`.
- [ ] `test_board_displays_last_roll_with_summary_above_actions_even_in_trade_phase()` — `last-roll-panel` widoczny w fazie `trade` i zawiera `summary` z logu.
- [ ] `test_board_executes_abandon_via_livewire_and_redirects_to_lobby()` — status `Abandoned`, wynik `Loss`, redirect do `lobby`.
- [ ] `test_board_denies_access_to_non_participant_and_redirects_guest()` — `403` dla obcego użytkownika, redirect do `login` dla gościa.
- [ ] `test_board_hides_actions_for_inactive_statuses_and_other_players_turn()` — `Waiting`, `Finished`, `Abandoned`, `current_seat !== seat`, `result !== null`.
- [ ] `test_victory_modal_is_rendered_once_for_won_single_player_game()` — brak zduplikowanego modala w DOM (`substr_count($html, 'data-test="victory-modal"') === 1`).

## Ustalenia przed startem

1. **Skill `livewire-flux-thin-ui`:** Zaktualizowany — na planszy `/games/{code}` dopuszcza cienkie akcje Livewire SFC delegujące do `app/Domain/Game/Actions/`, przy zachowaniu istniejących tras `POST` i architektury DDD-light.
2. **Pliki SVG (`ikony-zwierzat-svg-*.zip`):** Użytkownik dostarczy archiwum ZIP z ikonami zwierząt bezpośrednio w kontekście uruchomienia `/implementer`.
3. **Asercja w `AbandonGameTest.php`:** Zaktualizować test `test_active_game_board_renders_abandon_button_and_confirmation_modal()` tak, aby sprawdzał `wire:click="abandon"` zamiast `route('games.abandon', $game)`.

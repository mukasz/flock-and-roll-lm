# Plan 019: Kompaktowy pasek przeciwników i podgląd stada na planszy PvP

- **Zadanie Linear:** [SUP-32](https://linear.app/superfarmer-lite-lm/issue/SUP-32/m4-04-kompaktowy-pasek-przeciwnikow-i-podglad-stada-na-planszy-pvp) — M4-04: Kompaktowy pasek przeciwników i podgląd stada na planszy PvP
- **Branch docelowy:** `sup-32`
- **Baza odniesienia:** `master` (`d8e6bc8`)

## Cel i zakres

Zastąpienie tymczasowego placeholdera `Strefa przeciwnika` na planszy PvP kompaktowym, przewijanym w poziomie paskiem kart przeciwników (postęp `X/5`, ikony psów obronnych, znacznik aktywnej tury oraz status `Opuścił`), dodanie wyraźnego banera tury nad strefą akcji oraz modala z podglądem pełnego stada (7 gatunków) po kliknięciu w kartę przeciwnika.

Zakres jest wyłącznie odczytowy (bez mutacji stanu gry) i mieści się w jednym atomowym PR: 2 pliki produkcyjne + 2 pliki testowe.

## Lista plików do utworzenia / modyfikacji

### 1. `app/Domain/Game/DTO/GameState.php` (modyfikacja)
Dodanie małego helpera domenowego, aby widok nie liczył postępu do zwycięstwa samodzielnie:
- `public function farmSpeciesCount(int $seat): int`
  - Wywołuje `$this->assertSeatExists($seat)`.
  - Zlicza, ile gatunków z `self::VICTORY_ANIMALS` ma liczbę sztuk `>= 1` (zwraca `0..5`).

### 2. `resources/views/pages/games/⚡show.blade.php` (modyfikacja)
Cienkie helpery odczytowe w klasie Livewire SFC:
- `public function tablePlayers(): Collection` (`@return Collection<int, GamePlayer>`)
  - Zwraca wszystkich graczy danej partii z eager-load `with('user')` posortowanych rosnąco po `seat`.
- `public function opponents(): Collection` (`@return Collection<int, GamePlayer>`)
  - Filtruje `tablePlayers()` do graczy o `id !== $this->currentPlayer->id` (dla trybu PvP to 1–4 przeciwników).
- `public function activeTurnPlayer(Collection $players): ?GamePlayer`
  - Zwraca gracza, którego `seat === $this->game->current_seat` (z kolekcji przekazanej z widoku, bez ponownego zapytania DB).
- `public function hasOpponentLeft(GamePlayer $opponent): bool`
  - Zwraca `$this->game->status === GameStatus::InProgress && $opponent->result !== null`.
  - Dzięki ograniczeniu do `GameStatus::InProgress` po normalnym zakończeniu partii (`Finished`) przegrani przeciwnicy nie są oznaczani jako „Opuścił”.
- `public function isOpponentTurn(GamePlayer $opponent): bool`
  - Zwraca `$this->game->status === GameStatus::InProgress && $opponent->result === null && $this->game->current_seat === $opponent->seat`.
- `public function seatHerdCount(int $seat, Animal $animal): int`
  - Bezpiecznie odczytuje `$this->gameState()->herdCount($seat, $animal)` z guardem `if (! $state->hasSeat($seat)) { return 0; }`.
- `public function seatFarmProgress(int $seat): int`
  - Bezpiecznie odczytuje `$this->gameState()->farmSpeciesCount($seat)` z guardem `if (! $state->hasSeat($seat)) { return 0; }`.
- `public function playerDisplayName(GamePlayer $player): string`
  - Zwraca `$player->user?->name ?? "Miejsce {$player->seat}"`.

Zmiany w szablonie Blade (`@if (! $isWaiting)`):
1. **Wstępne obliczenia w `@php`:**
   - Ładowanie `$tablePlayers = ! $isWaiting && $game->mode !== GameMode::Single ? $this->tablePlayers() : collect();` raz na render (brak N+1).
   - `$opponents`, `$activeTurnPlayer`.
2. **Pasek przeciwników** (zastępuje placeholder `data-test="opponent-panel"` dla `$game->mode !== GameMode::Single`):
   - Kontener `data-test="opponent-panel"` z poziomym przewijaniem na małych ekranach (`flex gap-2 overflow-x-auto pb-1 snap-x snap-mandatory sm:grid sm:grid-cols-2 sm:overflow-visible md:grid-cols-4`).
   - Każda karta przeciwnika jest owinięta w `<flux:modal.trigger name="opponent-herd-{{ $opponent->seat }}">` (bez roundtripu do serwera — odporne na `wire:poll.2s.visible`, spójne z `bank-panel`).
   - Przycisk karty (`type="button"`, `wire:key="opponent-card-{{ $opponent->seat }}"`, `data-test="opponent-card-{{ $opponent->seat }}"`, `min-w-[9.5rem] shrink-0 snap-start rounded-xl border px-3 py-2 text-left transition`):
     - **Aktywna tura:** wyróżnione obramowanie (np. `border-emerald-400 bg-emerald-50/70 ring-1 ring-emerald-300 dark:border-emerald-600 dark:bg-emerald-950/30 dark:ring-emerald-700`) + mały badge `Tura` (`data-test="opponent-turn-badge-{{ $opponent->seat }}"`).
     - **Opuścił grę:** wyszarzenie (`border-zinc-200 bg-zinc-100/80 opacity-65 dark:border-zinc-700 dark:bg-zinc-900/50`) + badge `Opuścił` (`data-test="opponent-left-badge-{{ $opponent->seat }}"`).
     - **Domyślna karta:** spójna z panelem stada (`border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900/60`).
     - **Zawartość karty (kompaktowe 2 linie, ~60–68 px wysokości pod `360–412 px`):**
       - Linia 1: skrócona nazwa gracza (`truncate text-xs font-semibold`) + badge statusu (`Tura` lub `Opuścił`).
       - Linia 2: postęp stada `<span data-test="opponent-progress-{{ $opponent->seat }}">{{ $progress }}/5</span>` oraz małe ikonki posiadanych psów (`<x-animal-icon name="small_dog" />` / `<x-animal-icon name="big_dog" />` z `data-test="opponent-dog-{{ $opponent->seat }}-{{ $dog->value }}"`, renderowane tylko gdy `count >= 1`, ewentualnie liczba gdy `count > 1`).
3. **Baner tury nad strefą akcji** (dla `$game->status === GameStatus::InProgress && $game->mode !== GameMode::Single`, umieszczony po `last-roll-panel`, bezpośrednio nad `turn-action-panel` / `waiting-for-turn-panel` — zachowuje asercję kolejności `last-roll-panel < turn-action-panel` z `GameBoardTest`):
   - `data-test="turn-banner"`:
     - Gdy `$this->canAct()`: wyróżniony styl emerald i tekst **`Twoja tura`**.
     - W przeciwnym razie: styl amber/neutral i tekst **`Tura gracza: {{ $activeTurnPlayer ? $this->playerDisplayName($activeTurnPlayer) : "Miejsce {$game->current_seat}" }}`**.
   - Drobna aktualizacja `waiting-for-turn-panel`: zamiast samego numeru miejsca wyświetla nazwę aktywnego gracza (`Oczekiwanie na ruch gracza: ...`).
4. **Modal pełnego stada przeciwnika** (w sekcji `@if (! $isWaiting && $game->mode !== GameMode::Single)`, spójny wizualnie z `bank-panel`):
   - Dla każdego przeciwnika osobny `<flux:modal name="opponent-herd-{{ $opponent->seat }}" class="w-full max-w-md" data-test="opponent-herd-modal-{{ $opponent->seat }}">` (maks. 4 modale w PvP).
   - Nagłówek: nazwa gracza (`<flux:heading size="lg">`), podtytuł `Miejsce {{ $opponent->seat }} · {{ $progress }}/5 gatunków` oraz opcjonalny badge `Opuścił`.
   - Siatka 7 gatunków (`Animal::cases()`), `grid-cols-2 gap-2.5 sm:grid-cols-3` — identyczny układ jak w `bank-panel`, z `data-test="opponent-herd-{{ $opponent->seat }}-{{ $animal->value }}"`, ikoną `<x-animal-icon>` i dokładną liczbą sztuk.
   - Stopka z `<flux:modal.close>` i przyciskiem `Zamknij`.

> Uwaga o spójności z repozytorium: opis zadania w Linearze wspomina o „Testach (Pest)”, jednak projekt używa **PHPUnit 12** (`tests/Feature/Game/GameBoardTest.php`, `tests/Unit/Domain/Game/GameStateTest.php`). Testy zostaną napisane w PHPUnit zgodnie z `.agent/skills/feature-testing-phpunit/SKILL.md`.

### 3. `tests/Unit/Domain/Game/GameStateTest.php` (modyfikacja)
Testy jednostkowe nowego helpera `farmSpeciesCount()`.

### 4. `tests/Feature/Game/GameBoardTest.php` (modyfikacja)
Testy renderowania paska przeciwników, banera tury i modala pełnego stada dla gry 3-osobowej PvP.

## Wpływ na bazę danych i współbieżność

- **Migracja:** brak. Wszystkie potrzebne dane (`games.current_seat`, `games.status`, `games.state` JSONB, `game_players.seat`, `game_players.result`, `users.name`) już istnieją.
- **Transakcje i `lockForUpdate()`:** brak nowych mutacji — warstwa wyłącznie odczytowa.
- **Zmiany w `games.state` (`JSONB`):** brak.
- **Odporność na `wire:poll.2s.visible`:** modale per przeciwnik (`<flux:modal name="opponent-herd-{seat}">`) otwierają się po stronie klienta (Alpine/Flux), więc nie wywołują żądań Livewire i nie kolidują z pollingiem podczas tury przeciwnika.
- **Wydajność:** jedno zapytanie `tablePlayers()->with('user')` na render, bez zapytań N+1.

## Plan testów w PHPUnit (Checklist przypadków brzegowych)

### `tests/Unit/Domain/Game/GameStateTest.php`
1. `test_farm_species_count_counts_distinct_victory_animals_ignoring_guard_dogs_and_duplicates`:
   - Startowe stado (1 królik) → `1`.
   - Wielokrotne króliki + psy obronne (`small_dog`, `big_dog`) nie zwiększają wyniku powyżej liczby gatunków hodowlanych (`1`).
   - Komplet 5 gatunków hodowlanych → `5`.
2. `test_farm_species_count_throws_for_unknown_seat`:
   - Nieistniejący `seat` rzuca `InvalidArgumentException`.

### `tests/Feature/Game/GameBoardTest.php`
1. `test_pvp_board_renders_opponents_bar_with_progress_dogs_and_active_turn_for_three_players`:
   - Gra 3-osobowa PvP (`InProgress`), zalogowany gracz 1, `current_seat = 2`:
     - Pasek `opponent-panel` wyświetla karty `opponent-card-2` i `opponent-card-3` oraz **nie** zawiera karty zalogowanego gracza (`opponent-card-1`).
     - Poprawny postęp `X/5` (np. `opponent-progress-2` = `3/5`, `opponent-progress-3` = `1/5`).
     - Ikony psów renderowane tylko dla posiadanych psów (`opponent-dog-2-small_dog` widoczny, `opponent-dog-2-big_dog` oraz `opponent-dog-3-small_dog` niewidoczne).
     - `opponent-turn-badge-2` widoczny, `opponent-turn-badge-3` niewidoczny.
     - `turn-banner` wyświetla `Tura gracza: [Imię gracza 2]`.
2. `test_pvp_turn_banner_shows_your_turn_for_active_player`:
   - Gdy `current_seat === currentPlayer->seat`, `turn-banner` wyświetla `Twoja tura`, a żadna karta przeciwnika nie ma `opponent-turn-badge-*`.
3. `test_pvp_board_marks_opponent_who_left_during_in_progress_game`:
   - Przeciwnik z `result = GameResult::Loss` w grze `InProgress` ma `opponent-left-badge-{seat}` z tekstem `Opuścił` i nie ma `opponent-turn-badge-{seat}`.
   - Po zmianie statusu gry na `Finished` przegrani przeciwnicy **nie** mają `opponent-left-badge-*`.
4. `test_pvp_board_renders_opponent_herd_modal_with_all_seven_species`:
   - Dla każdego przeciwnika w grze 3-osobowej istnieje modal `opponent-herd-modal-{seat}` zawierający wszystkie 7 gatunków `data-test="opponent-herd-{seat}-{animal}"` z poprawnymi liczbami sztuk (również `0` dla nieposiadanych).
5. `test_single_player_board_hides_opponents_bar_and_pvp_turn_banner`:
   - W trybie `Single` nie renderują się `opponent-panel`, `turn-banner` ani `opponent-herd-modal-*`.

Po implementacji uruchomić `composer ci:check` (`pint --parallel --test`, `phpstan analyse`, `php artisan test`).

## Niejasności / Pytania przed startem

1. Czy w trybie `Finished` (po wygranej jednego z graczy) pasek przeciwników ma nadal być widoczny jako podsumowanie stołu (bez badge'a `Tura` i `Opuścił`), tak jak zakłada powyższy plan? *(Domyślna propozycja: tak — przydatne do podejrzenia końcowych stad).*
2. Czy w razie niepełnego stanu `games.state` (gracz usunięty z `seats`) karta przeciwnika ma pokazywać `0/5` i zera w modalu, tak jak `playerHerdCount()`? *(Domyślna propozycja: tak).*

# Plan 021: Opuszczenie gry w trakcie partii PvP i zwrot zwierząt do banku

- **Zadanie Linear:** [SUP-33](https://linear.app/superfarmer-lite-lm/issue/SUP-33/m4-05-opuszczenie-gry-w-trakcie-partii-pvp-i-zwrot-zwierzat-do-banku) — *M4-05: Opuszczenie gry w trakcie partii PvP i zwrot zwierząt do banku*
- **Branch:** `sup-33`
- **Zakres:** 1 atomowy PR (4 pliki produkcyjne + testy PHPUnit)

---

## Cel i zakres

Obsługa wyjścia gracza w trakcie aktywnej partii PvP (`mode = pvp`, `status = in_progress`): zwrot wszystkich jego zwierząt do banku, oznaczenie jego rekordu `game_players.result` jako `GameResult::Loss` (spójnie z istniejącym enumem w repo), natychmiastowe przekazanie tury kolejnemu aktywnemu graczowi (jeśli wyszedł aktywny gracz) oraz automatyczne zakończenie partii z wynikiem `GameResult::Win` (walkower), gdy przy stole pozostaje tylko 1 aktywny gracz. Tryb Solo (`SinglePlayerStrategy`) oraz obsługa poczekalni PvP (`status = waiting`) pozostają bez zmian.

---

## Analiza aktualnego stanu kodu (ważne ustalenia)

- `AbandonGameAction::execute()` działa już w `DB::transaction()` z `lockGame()` (`lockForUpdate()`) i `findAuthorizedPlayer()`, ale **nie sprawdza**, czy `$player->result !== null` (gracz, który już opuścił trwającą partię PvP, mógłby ponowić akcję).
- `GameState::removeSeat(int $seat)` już istnieje — zwraca wszystkie zwierzęta z `state.seats[seat]` do `state.bank` przez `transferToBank()` i usuwa miejsce ze stanu. Widok `resources/views/pages/games/⚡show.blade.php` (`seatHerdCount()`, `seatFarmProgress()`) już bezpiecznie zwraca `0` dla usuniętego miejsca.
- `PvpGameStrategy::endTurn()` już pomija graczy z `result !== null` (`whereNull('result')`), **ale** jeśli w trakcie `abandon()` najpierw oznaczymy wychodzącego gracza jako `Loss`, a potem wywołamy `endTurn()`, to `array_search($game->current_seat, $activeSeats, true)` zwróci `false` i `endTurn()` zawsze przeskoczy na `$activeSeats[0]` zamiast na **kolejne** miejsce po opuszczonym (np. w grze 4-osobowej po wyjściu gracza 2 kolejka przeskoczyłaby na 1 zamiast 3). Dlatego przy przekazaniu tury po wyjściu bieżącego gracza należy wyznaczyć pierwsze aktywne miejsce `> $leavingSeat` (lub zawinąć do `$activeSeats[0]` z inkrementacją `turn_count`).
- Przycisk i modal `abandon-game` w `resources/views/pages/games/⚡show.blade.php` już istnieją (`data-test="open-abandon-game-modal"`, `data-test="confirm-abandon-game-button"`), ale `canAbandon()` nie sprawdza `$this->currentPlayer->result === null`, a komunikat modala informuje wyłącznie o porzuceniu całej gry zamiast o zwrocie zwierząt do banku.
- Testy w repozytorium używają **PHPUnit 12** (`extends TestCase`, `use RefreshDatabase;`, metody `test_...()`), nie Pest.

---

## Lista plików do utworzenia / modyfikacji

### 1. `app/Domain/Game/Exceptions/CannotAbandonGameException.php` (modyfikacja)
- Dodać metodę fabryczną:
  ```php
  public static function playerAlreadyAbandoned(): self
  ```
  z polskim komunikatem, np. `'Już opuściłeś tę grę.'`.

### 2. `app/Domain/Game/Actions/AbandonGameAction.php` (modyfikacja)
- Wewnątrz `DB::transaction()`, po `ensureAbandonable($lockedGame)`, dodać sprawdzenie:
  ```php
  $this->ensurePlayerActive($player);
  ```
  — rzuca `CannotAbandonGameException::playerAlreadyAbandoned()`, jeśli `$player->result !== null`.

### 3. `app/Domain/Game/Strategies/PvpGameStrategy.php` (modyfikacja)
- W `abandon(Game $game, GamePlayer $player): void`:
  - Zachować istniejącą obsługę `GameStatus::Waiting && $player->seat !== 1` (gość opuszcza poczekalnię → `removeSeat()`, log, `delete()`).
  - Zachować istniejącą obsługę `GameStatus::Waiting` dla hosta (`status = Abandoned`, `result = GameResult::Loss`, log).
  - Wydzielić prywatną metodę `abandonInProgressGame(Game $game, GamePlayer $player, GameState $state): void` dla `GameStatus::InProgress`:
    1. `$state->removeSeat($player->seat)` — zwrot wszystkich zwierząt (w tym koni i psów) do `state.bank` i usunięcie miejsca ze stanu.
    2. `$player->update(['result' => GameResult::Loss])` (spójnie z istniejącym `GameResult` w repo; fakt opuszczenia odnotowuje wpis `type: 'abandon'` w `state.log`).
    3. Dopisanie wpisu do `state.log`:
       `['turn' => $game->turn_count, 'seat' => $player->seat, 'type' => 'abandon', 'summary' => "Tura {$game->turn_count} (Miejsce {$player->seat}): Gracz opuścił grę. Jego zwierzęta wróciły do banku."]`.
    4. Pobranie pozostałych aktywnych graczy (`$game->players()->whereNull('result')->orderBy('seat')->get()`).
    5. Jeśli `count($remainingActive) === 1`:
       - `$winner = $remainingActive->firstOrFail()`
       - `$winner->update(['result' => GameResult::Win])`
       - Dopisanie wpisu do `state.log` typu `'win'` (zwycięstwo walkowerem — pozostali gracze opuścili partię).
       - `$game->update(['status' => GameStatus::Finished, 'state' => $state->toArray()])`.
    6. Jeśli `count($remainingActive) === 0` (zabezpieczenie brzegowe):
       - `$game->update(['status' => GameStatus::Abandoned, 'state' => $state->toArray()])`.
    7. W przeciwnym razie (`>= 2` aktywnych graczy):
       - Jeśli `$game->current_seat === $player->seat`: wyznaczyć kolejne aktywne miejsce za pomocą wydzielonego helpera `nextSeatAfter(int $seat, array $activeSeats): array{seat: int, wrapped: bool}`:
         - pierwsze miejsce `$candidate > $seat` → `['seat' => $candidate, 'wrapped' => false]`,
         - w przeciwnym razie → `['seat' => $activeSeats[0], 'wrapped' => true]` (`turn_count + 1`).
       - Zaktualizować `state` (oraz ewentualnie `current_seat`, `phase = TurnPhase::Trade`, `turn_count`).
- W `endTurn(Game $game, GamePlayer $player): void`:
  - Potwierdzić, że zapytanie `->whereNull('result')` pomija graczy, którzy opuścili partię (`GameResult::Loss`).

### 4. `resources/views/pages/games/⚡show.blade.php` (modyfikacja)
- W `canAbandon(): bool`:
  ```php
  return $this->game->status->isActive()
      && $this->currentPlayer->result === null;
  ```
  (ukrywa przycisk i blokuje modal dla gracza, który już opuścił trwającą partię PvP).
- Dodać helper `abandonModalMessage(): string`:
  - Dla `GameMode::Pvp` i `GameStatus::InProgress`:
    `'Czy na pewno chcesz opuścić tę partię? Wszystkie Twoje zwierzęta wrócą do banku, a pozostali gracze będą kontynuować rozgrywkę.'`
  - Dla pozostałych przypadków (Solo oraz poczekalnia PvP): zachować dotychczasowy komunikat.
- Podmienić statyczny tekst w `<flux:subheading>` modala `abandon-game` na `{{ $this->abandonModalMessage() }}`.
- (Bez zmian) `hasOpponentLeft()` sprawdza już `$this->game->status === GameStatus::InProgress && $opponent->result !== null`, więc poprawnie wyszarza graczy, którzy opuścili partię.

### 5. Testy (modyfikacja)
- `tests/Unit/Domain/Game/PvpGameStrategyTest.php`
- `tests/Feature/Game/AbandonGameTest.php`

---

## Wpływ na bazę danych i współbieżność

- **Migracja:** **Nie jest wymagana.** Kolumna `game_players.result` jest typu `string` nullable (bez natywnego enuma PostgreSQL i bez `CHECK`).
- **Transakcyjność i blokady:** Cała mutacja odbywa się wewnątrz `AbandonGameAction::execute()` w `DB::transaction()` z `Game::query()->whereKey($id)->lockForUpdate()->firstOrFail()`. Kolejność sprawdzeń:
  1. `lockGame($game->id)`
  2. `findAuthorizedPlayer($lockedGame, $user)` (`AuthorizationException` / `403`)
  3. `ensureAbandonable($lockedGame)` (`CannotAbandonGameException`)
  4. `ensurePlayerActive($player)` (`CannotAbandonGameException`)
  5. `$strategy->abandon($lockedGame, $player)`
- **Struktura `games.state` (`JSONB`):**
  - `state.seats[leavingSeat]` zostaje opróżnione i usunięte przez `GameState::removeSeat()` (zwrot wszystkich gatunków do `state.bank` z zachowaniem niezmiennika sumy puli zwierząt).
  - `state.log` otrzymuje wpis `type: 'abandon'` (oraz dodatkowo `type: 'win'`, jeśli ostatni pozostały gracz wygrywa walkowerem).
- **Współbieżność:** Chroni przed wyścigiem jednoczesnego opuszczenia gry przez dwóch ostatnich graczy lub jednoczesnego rzutu kośćmi i opuszczenia gry.

---

## Plan testów w PHPUnit (Checklist przypadków brzegowych)

### Testy jednostkowe (`tests/Unit/Domain/Game/PvpGameStrategyTest.php`)
- `test_pvp_strategy_abandon_in_progress_three_player_game_returns_animals_to_bank_and_keeps_game_running()` — weryfikacja zwrotu konia, psów, królików itd. do banku, usunięcia miejsca ze stanu, `result = GameResult::Loss`, wpisu `'abandon'` w `log`, niezmienionego `status = InProgress` oraz niezmienionego `current_seat`, gdy wyszedł nieaktywny gracz.
- `test_pvp_strategy_abandon_in_progress_advances_turn_when_current_player_leaves()` — gra 4-osobowa, `current_seat = 2` opuszcza grę → tura natychmiast przechodzi na miejsce `3` (nie `1`!), `phase = Trade`, `turn_count` bez zmian.
- `test_pvp_strategy_abandon_in_progress_wraps_turn_and_increments_turn_count_when_last_seat_leaves()` — gra 3-osobowa, `current_seat = 3` opuszcza grę → tura przechodzi na miejsce `1`, `turn_count` rośnie o `1`.
- `test_pvp_strategy_abandon_in_progress_finishes_game_with_win_when_one_active_player_remains()` — gra 2-osobowa (lub przedostatni gracz w 3-osobowej) → `status = Finished`, wychodzący ma `GameResult::Loss`, ostatni aktywny ma `GameResult::Win`, zwierzęta wychodzącego wracają do banku, w `log` są wpisy `'abandon'` i `'win'`.

### Testy Feature (`tests/Feature/Game/AbandonGameTest.php`)
- `test_pvp_player_can_abandon_in_progress_three_player_game_and_animals_return_to_bank()` — pełny flow HTTP `POST games.abandon`, redirect do `lobby` z flash `status`, weryfikacja bazy (`game_players.result = loss`, `state.bank`, usunięte miejsce z `state.seats`, `status = in_progress`).
- `test_pvp_current_player_leaving_passes_turn_to_next_active_player()` — wyjście aktywnego gracza z gry 3-osobowej, a następnie poprawny ruch kolejnego gracza w tej samej partii.
- `test_pvp_second_to_last_player_leaving_awards_win_to_remaining_player()` — wyjście przedostatniego gracza kończy partię (`Finished`) i przyznaje `GameResult::Win` ostatniemu aktywnemu.
- `test_pvp_player_who_already_abandoned_cannot_abandon_again()` — ponowny `POST games.abandon` gracza z `result = Loss` przy trwającej partii (`InProgress`) zwraca błąd i nie zmienia stanu gry ani wyniku.
- `test_pvp_in_progress_modal_mentions_returning_animals_to_bank()` — sprawdzenie widoku `games.show` dla gracza PvP `in_progress` (widoczny przycisk `open-abandon-game-modal`, komunikat o zwrocie zwierząt do banku) oraz ukrycie przycisku dla gracza z `result = Loss`.
- `test_single_player_abandon_behavior_remains_unchanged()` — upewnienie się, że tryb Solo nadal ustawia `GameStatus::Abandoned` i `GameResult::Loss` (istniejące testy już to pokrywają + asercja komunikatu modala bez wzmianki o kontynuowaniu przez innych).

### Bramka jakości
- `composer ci:check` (`pint --parallel --test`, `phpstan analyse`, `php artisan test` na PostgreSQL `flock_and_roll_test`).

---

## Ustalenia projektowe

- **Wartość `GameResult`:** Używamy istniejącego `GameResult::Loss` (spójnie z trybem Solo i poczekalnią PvP). Fakt opuszczenia partii w trakcie zapisywany jest w `games.state.log` jako wpis `type: 'abandon'`.
- **Usuwanie miejsca ze stanu:** Reużywamy istniejącą metodę `GameState::removeSeat($seat)` (zwraca wszystkie zwierzęta do banku i usuwa klucz `state.seats[seat]`).

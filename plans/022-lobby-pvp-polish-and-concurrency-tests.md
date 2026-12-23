# Plan 022: Szlify w `/lobby` oraz testy współbieżności i E2E dla trybu PvP

- **Zadanie Linear:** [SUP-34](https://linear.app/superfarmer-lite-lm/issue/SUP-34/m4-06-szlify-w-lobby-oraz-testy-wspolbieznosci-pvp)
- **Branch:** `sup-34`
- **Status:** Zaimplementowano (PR #32 — APPROVED)

## Cel i zakres

Poprawienie czytelności pokoi PvP na liście `/lobby` (licznik miejsc przy stole np. `3/5 graczy` oraz kontekstowe etykiety akcji „Poczekalnia” / „Wróć do gry” / „Podgląd”) oraz zabezpieczenie trybu PvP dedykowanymi testami współbieżności (guardy po `lockForUpdate()`), przypadków brzegowych i pełnym scenariuszem E2E w **PHPUnit 12** (repozytorium nie używa Pesta).

> [!NOTE]
> W opisie zadania w Linearze pojawiła się nazwa „Pest”, ale zgodnie z `composer.json` i `.agent/skills/feature-testing-phpunit/SKILL.md` testy piszemy wyłącznie jako klasowe testy **PHPUnit 12** (`extends TestCase`, `use RefreshDatabase;`, metody `test_...(): void`) uruchamiane na PostgreSQL (`flock_and_roll_test`).

## Analiza istniejącego stanu (brak duplikacji)

- `JoinGameAction`, `StartGameAction`, `AdvancePhaseAction` i `AbandonGameAction` mają już transakcje `DB::transaction()` z blokadą pesymistyczną `lockForUpdate()` i stałą kolejnością sprawdzeń.
- `GameMode::Pvp->label()` zwraca już `'PvP (2–5 graczy)'` (zachowujemy spójność z `livewire-flux-thin-ui` i `LobbyTest::test_enums_provide_polish_labels`).
- `PvpGameStrategy::abandon()` w statusie `Waiting` usuwa wiersz `game_players` dla gościa (`$player->delete()`), więc `withCount('players')` w `/lobby` zwraca dokładną liczbę graczy przy stole.
- Nie są wymagane żadne zmiany w `app/Domain/Game/`, `routes/web.php` ani w `database/migrations/`.

## Lista plików do utworzenia / modyfikacji

1. **Modyfikacja:** `resources/views/pages/⚡lobby.blade.php`
   - W metodzie `games(): Collection` dodać `->withCount('players')` (jedna kwerenda bez problemu N+1).
   - Dodać cienki helper widoku oparty o enum `GameStatus`:
     ```php
     public function actionLabel(Game $game): string
     {
         return match ($game->status) {
             GameStatus::Waiting => 'Poczekalnia',
             GameStatus::InProgress => 'Wróć do gry',
             GameStatus::Finished, GameStatus::Abandoned => 'Podgląd',
         };
     }
     ```
   - Dodać opcjonalny helper `playersLabel(Game $game): string` (dla `GameMode::Pvp` zwraca `"{$game->players_count}/".JoinGameAction::MAX_PLAYERS." graczy"`, dla pozostałych trybów `'—'`).
   - W tabeli gier dodać kolumnę **Gracze** (po kolumnie **Tryb**) z atrybutem `data-test="game-players-count-{{ $game->code }}"`.
   - W kolumnie **Akcja** użyć `{{ $this->actionLabel($game) }}` (zachowując istniejące atrybuty `data-test="resume-game-{{ $game->code }}"` dla aktywnych i `data-test="view-game-{{ $game->code }}"` dla archiwalnych).
   - Pozostawić `{{ $game->mode->label() }}` w kolumnie **Tryb** oraz istniejący przycisk/modal tworzenia gier bez zmian.

2. **Modyfikacja:** `tests/Feature/LobbyTest.php`
   - Zaktualizować istniejące asercje `'Wznów grę'` w:
     - `test_active_games_show_resume_button_linking_to_game_page()` → oczekiwać `'Poczekalnia'` dla `Waiting` i `'Wróć do gry'` dla `InProgress`, bez `'Podgląd'`.
     - `test_archived_games_show_preview_button_linking_to_game_page_when_filter_disabled()` → oczekiwać `'Podgląd'`, bez `'Poczekalnia'` i bez `'Wróć do gry'`.
   - Dodać test `test_lobby_displays_pvp_mode_and_player_count_with_contextual_action_labels()`.

3. **Modyfikacja:** `tests/Feature/Game/PvpWaitingRoomTest.php`
   - Zaktualizować `test_created_pvp_room_is_visible_in_lobby_as_active_waiting_game()`: zastąpić `assertSee('Wznów grę')` przez `assertSee('Poczekalnia')` oraz dodać asercje `assertSee('PvP (2–5 graczy)')` i `assertSee('1/5 graczy')` / `data-test="game-players-count-{$game->code}"`.

4. **Utworzenie:** `tests/Feature/Game/PvpConcurrencyAndE2eTest.php`
   - Nowa klasa testów PHPUnit (`extends TestCase`, `use RefreshDatabase;`) pokrywająca scenariusze współbieżności/stale-state, edge-case'y oraz pełny scenariusz E2E trybu PvP.

## Wpływ na bazę danych i współbieżność

- **Migracje:** brak.
- **Zmiany w `games.state` (`JSONB`):** brak.
- **Współbieżność:** brak nowych mutacji w `/lobby` (widok wyłącznie do odczytu z `withCount('players')`). Istniejące akcje domenowe już wykorzystują `DB::transaction()` + `lockForUpdate()`.
- **Uwaga dot. testów współbieżności w PHPUnit:** `RefreshDatabase` wykonuje testy w jednej transakcji PostgreSQL, dlatego testy deterministycznie weryfikują guardy po `lockForUpdate()` przy użyciu nieaktualnej (stale) instancji modelu `Game` (np. pobranej przed zajęciem ostatniego miejsca lub przed startem partii) oraz asercji niezmienników `state` (suma zwierząt = pula całkowita z `Animal`, brak duplikatów wpisów w `log`).

## Plan testów w PHPUnit (Checklist przypadków brzegowych)

### `tests/Feature/LobbyTest.php`
- [x] `test_active_games_show_resume_button_linking_to_game_page()` — `Waiting` pokazuje `'Poczekalnia'`, `InProgress` pokazuje `'Wróć do gry'`, brak `'Podgląd'`, poprawne `href` i `data-test="resume-game-*"`.
- [x] `test_archived_games_show_preview_button_linking_to_game_page_when_filter_disabled()` — `Finished` i `Abandoned` pokazują `'Podgląd'`, brak `'Poczekalnia'` i `'Wróć do gry'`.
- [x] `test_lobby_displays_pvp_mode_and_player_count_with_contextual_action_labels()` — pokój PvP `Waiting` (2 graczy) pokazuje `PvP (2–5 graczy)`, `2/5 graczy` (`data-test="game-players-count-..."`) i `'Poczekalnia'`; pokój PvP `InProgress` (3 graczy) pokazuje `3/5 graczy` i `'Wróć do gry'`; gra `Single` pokazuje `'—'` w kolumnie graczy i `'Wróć do gry'`; po wyjściu gościa z poczekalni licznik spada (np. z `3/5 graczy` na `2/5 graczy`).

### `tests/Feature/Game/PvpWaitingRoomTest.php`
- [x] `test_created_pvp_room_is_visible_in_lobby_as_active_waiting_game()` — sprawdza `'Poczekalnia'`, `'PvP (2–5 graczy)'` i `'1/5 graczy'`.

### `tests/Feature/Game/PvpConcurrencyAndE2eTest.php`
- [x] `test_joining_last_seat_blocks_concurrent_sixth_player_and_preserves_invariants()` — pokój z 4 graczami; 5. gracz dołącza poprawnie (zajmuje `seat = 5`), 6. gracz próbujący dołączyć otrzymuje `CannotJoinGameException` (pełny pokój); `game_players` ma dokładnie 5 rekordów (`1..5`), brak nadmiarowego wpisu w `log`, a suma każdego gatunku w banku + u graczy równa się puli całkowitej z `Animal`.
- [x] `test_double_start_game_action_with_stale_model_rejects_second_call()` — host pobiera dwie niezależne instancje `$gameFirst` i `$gameSecond` w statusie `Waiting`; pierwsze `StartGameAction::execute($gameFirst, $host)` przełącza na `InProgress` (`turn_count = 1`, `current_seat = 1`, `phase = Trade`); drugie wywołanie z `$gameSecond` rzuca `CannotStartGameException` (`forStatus(GameStatus::InProgress)`), nie duplikuje wpisu `type = 'start'` w `log` i nie resetuje stanu.
- [x] `test_player_who_left_in_progress_game_cannot_trade_or_roll()` — w partii PvP 3-osobowej gracz opuszcza grę (`AbandonGameAction`); próba `AdvancePhaseAction` w fazie `Trade` (zarówno `action = 'trade'`, jak i `skip`) oraz po przestawieniu na fazę `Roll` (nawet na stale `$game`) rzuca `CannotAdvancePhaseException` (`playerAlreadyFinished()`), nie zmienia stanu ani `log`.
- [x] `test_actions_are_rejected_after_pvp_game_finishes_even_with_stale_game_model()` — po zakończeniu partii (`status = Finished`) próba `trade` i `roll` przez zwycięzcę oraz przegranego (ze stale instancją `$game`) rzuca `CannotAdvancePhaseException` (`forStatus(GameStatus::Finished)`), wyniki graczy (`Win`/`Loss`) i `state` pozostają nienaruszone.
- [x] `test_player_cannot_act_out_of_turn_in_pvp_game()` — gracz aktywny z `current_seat !== player->seat` próbujący wykonać `trade` i `roll` otrzymuje `CannotAdvancePhaseException` (`notPlayerTurn()`), stan bez zmian.
- [x] `test_full_pvp_end_to_end_scenario()` — pełny przebieg z użyciem deterministycznego `DiceRoller`:
  1. Utworzenie pokoju PvP przez hosta (`seat = 1`).
  2. Dołączenie 3 graczy (`seat = 2, 3, 4` — łącznie 4/5).
  3. Start gry przez hosta (`StartGameAction`) → `InProgress`, `turn_count = 1`, `current_seat = 1`, `phase = Trade`.
  4. Kilka tur z wymianą (`trade` / `skip`) oraz rzutem kostkami (`roll`), w tym co najmniej jeden atak drapieżnika (np. `Fox` lub `Wolf`).
  5. Opuszczenie partii przez 1 gracza (`AbandonGameAction`) → jego zwierzęta wracają do banku, jego `result = Loss`, tura przechodzi na kolejnego aktywnego gracza.
  6. Dokończenie zwycięskiego stada (1 królik, 1 owca, 1 świnia, 1 krowa, 1 koń) przez jednego z pozostałych graczy → `status = Finished`, zwycięzca ma `GameResult::Win`, pozostali aktywni gracze dostają `GameResult::Loss`.
  7. Weryfikacja końcowego inwariantu puli `Animal` (suma w banku + u wszystkich graczy = `totalPool()`) oraz obecności zdarzeń (`join`, `start`, `trade`, `roll`, `abandon`, `win`) w `games.state['log']`.

## Weryfikacja

- `composer ci:check` (`pint --parallel --test`, `phpstan analyse`, `php artisan test` na `flock_and_roll_test`).

## Niejasności / Pytania przed startem

Brak pytań blokujących. Wszystkie decyzje projektowe (użycie PHPUnit 12, etykiety `'Poczekalnia'` / `'Wróć do gry'` / `'Podgląd'`, licznik `withCount('players')` w kolumnie **Gracze**) wynikają bezpośrednio z wymagań `SUP-34` i konwencji repozytorium.

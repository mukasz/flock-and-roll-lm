# Plan 020: Modal końca gry (zwycięstwo / przegrana) dla wszystkich graczy w trybie PvP

- **Zadanie Linear:** [SUP-37](https://linear.app/superfarmer-lite-lm/issue/SUP-37/modal-konca-gry-zwyciestwo-przegrana-dla-wszystkich-graczy-w-trybie)
- **Branch:** `sup-37`

## Cel i zakres

Rozszerzenie modala końcowego (`data-test="victory-modal"`) w komponencie planszy gry tak, aby po zakończeniu partii (`GameStatus::Finished`) wyświetlał się zarówno w trybie `Single`, jak i `Pvp` — wszystkim graczom przy stole (zwycięzcy z komunikatem zwycięstwa, pozostałym graczom z informacją, kto wygrał). Zmiana ogranicza się do cienkiej warstwy prezentacji Livewire SFC i testów Feature w PHPUnit (1 plik produkcyjny + testy, atomowy PR).

## Lista plików do utworzenia / modyfikacji

1. **Modyfikacja:** `resources/views/pages/games/⚡show.blade.php`
   - Zastąpienie metody `hasWonSinglePlayer(): bool` (nigdy nieużywanej poza tym komponentem) zestawem małych helperów widoku opartych o enumy:
     - `public function hasGameFinished(): bool` — zwraca `true` wyłącznie dla `in_array($this->game->mode, [GameMode::Single, GameMode::Pvp], true) && $this->game->status === GameStatus::Finished`.
     - `public function hasCurrentPlayerWon(): bool` — zwraca `$this->currentPlayer->result === GameResult::Win`.
     - `public function winnerPlayer(Collection $players): ?GamePlayer` — wyszukuje w już pobranej kolekcji `$tablePlayers` (eager-loadowanej z `user`) gracza z `result === GameResult::Win` (brak dodatkowych zapytań do bazy).
   - W bloku `@php` (linie ~586–602) wykorzystać istniejące `$tablePlayers` oraz `playerDisplayName($winner)` do przygotowania zmiennych widoku dla modala:
     - `$showEndGameModal = $this->hasGameFinished();`
     - `$hasWon = $showEndGameModal && $this->hasCurrentPlayerWon();`
     - `$winnerPlayer = $showEndGameModal && ! $hasWon && $isPvpBoard ? $this->winnerPlayer($tablePlayers) : null;`
     - `$winnerName = $winnerPlayer ? $this->playerDisplayName($winnerPlayer) : null;`
   - W szablonie modala (linie ~1491–1541):
     - Zmienić warunek z `@if ($this->hasWonSinglePlayer())` na `@if ($showEndGameModal)`.
     - Dodać stabilny `wire:key="end-game-modal-{{ $game->id }}"` na głównym `<div>` modala, aby morphing Livewire / `wire:poll` nie duplikował modala w DOM i nie resetował stanu Alpine `showVictoryModal` po kliknięciu `Zobacz planszę`.
     - Zachować dotychczasowe selektory `data-test="victory-modal"`, `data-test="close-victory-modal"`, `data-test="victory-lobby-link"` oraz `href="{{ route('lobby') }}"` dla pełnej kompatybilności z istniejącymi testami `Single`.
     - Wariant **zwycięzca** (`$hasWon === true`):
       - obramowanie `border-emerald-200 dark:border-emerald-800`,
       - `<flux:badge color="emerald" size="sm">Zwycięstwo</flux:badge>`,
       - nagłówek `Gratulacje! Wygrałeś!`,
       - opis `Skompletowałeś całe stado wszystkich 5 gatunków hodowlanych: królika, owcę, świnię, krowę i konia.`
     - Wariant **przegrany** (`$hasWon === false`):
       - obramowanie `border-zinc-200 dark:border-zinc-700`,
       - `<flux:badge color="zinc" size="sm">Koniec gry</flux:badge>`,
       - nagłówek `{{ $winnerName ? "Wygrał gracz: {$winnerName}" : 'Koniec gry' }}`,
       - opis `Partia została zakończona — zwycięzca skompletował wszystkie 5 gatunków hodowlanych.`
     - Wspólna karta z liczbą tur (`$game->turn_count`) oraz przyciski akcji `Zobacz planszę` i `Wróć do lobby`.
   - Bez zmian w `shouldPoll()` — gdy partia przechodzi w `GameStatus::Finished`, metoda zwraca `false`, dzięki czemu po ostatnim odświeżeniu `wire:poll` polling zatrzymuje się automatycznie.

2. **Modyfikacja:** `tests/Feature/Game/WinConditionTest.php`
   - Zachowanie bez zmian wszystkich istniejących testów trybu `Single` (oraz istniejących testów w `tests/Feature/Game/GameBoardTest.php`).
   - Dopisanie testów Feature dla trybu `Pvp` (szczegóły poniżej).

## Wpływ na bazę danych i współbieżność

- **Migracje:** Brak (nie zmieniamy schematu `games` ani `game_players`).
- **Struktura `games.state` (`JSONB`):** Bez zmian.
- **Transakcyjność / `lockForUpdate()`:** Nie dotyczy — zmiana dotyczy wyłącznie warstwy odczytu i renderowania modala końcowego w Livewire SFC. Mutacje kończące partię PvP (ustawienie `GameStatus::Finished`, `GameResult::Win` i `GameResult::Loss`) są już obsługiwane transakcyjnie przez istniejące akcje i `PvpGameStrategy`.
- **Odświeżanie przez `wire:poll`:** Przy kolejnym ticku `wire:poll.2s.visible` u oczekującego gracza Livewire przeładowuje publiczne właściwości `$game` i `$currentPlayer` z bazy, ustawia `shouldPoll()` na `false` i renderuje modal przegranej dokładnie raz.

## Plan testów w PHPUnit (Checklist przypadków brzegowych)

Klasa `tests/Feature/Game/WinConditionTest.php` (PHPUnit 12, PostgreSQL `flock_and_roll_test`):

- [ ] `test_pvp_finished_game_renders_victory_modal_for_winner_and_loss_modal_for_other_players()`
  - Zakończona partia `Pvp` z 3 graczami (`seat 1` = `GameResult::Win`, `seat 2` i `seat 3` = `GameResult::Loss`, np. `turn_count = 7`).
  - Zwycięzca widzi `data-test="victory-modal"` dokładnie raz (`substr_count($html, 'data-test="victory-modal"') === 1`), badge `Zwycięstwo`, `Gratulacje! Wygrałeś!`, `7`, `data-test="close-victory-modal"`, `data-test="victory-lobby-link"` z `href` do `route('lobby')`, oraz **nie** widzi przycisków akcji (`trade-form`, `roll-dice-button`, `open-abandon-game-modal`) ani `wire:poll.2s.visible`.
  - Obaj przegrani gracze widzą `data-test="victory-modal"` dokładnie raz, badge `Koniec gry`, `Wygrał gracz: {nazwa zwycięzcy}`, `7`, `data-test="close-victory-modal"`, `data-test="victory-lobby-link"` z `href` do `route('lobby')`, oraz **nie** widzą `Gratulacje! Wygrałeś!`, przycisków akcji ani `wire:poll.2s.visible`.
- [ ] `test_pvp_modal_is_not_rendered_for_inactive_or_non_finished_statuses()`
  - Dla partii `Pvp` w statusach `Waiting`, `InProgress` oraz `Abandoned` (z `result = GameResult::Loss` dla opuszczającego) odpowiedź `GET /games/{code}` nie zawiera `data-test="victory-modal"`.
- [ ] `test_pvp_waiting_player_sees_end_game_modal_after_livewire_poll_when_opponent_wins()`
  - Opcjonalna weryfikacja przez `Livewire::actingAs($loser)->test('pages::games.show', ['game' => $game])` (lub sprawdzenie zgodności nazwy komponentu używanej w testach): gdy w trakcie partii `InProgress` baza zostaje zaktualizowana na `Finished` (`Win` dla zwycięzcy, `Loss` dla oczekującego), ponowny render/refresh komponentu pokazuje modal `Koniec gry` z nazwą zwycięzcy i wyłącza polling.
- [ ] `test_game_board_renders_victory_modal_only_for_won_single_player_game()` (istniejący) — pozostaje zielony.
- [ ] `test_victory_modal_is_rendered_once_for_won_single_player_game()` w `GameBoardTest.php` (istniejący) — pozostaje zielony.

### Weryfikacja

- Uruchomić `composer ci:check` (`pint --parallel --test`, `phpstan analyse`, `php artisan test`).

## Niejasności / Pytania przed startem

Brak — wymaganie w `SUP-37` precyzyjnie określa zachowanie, etykiety i selektory dla obu wariantów modala.

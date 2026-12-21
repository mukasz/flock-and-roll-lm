# Plan 012: Sprawdzanie warunku zwycięstwa po handlu i rzucie kośćmi (strategia trybu gry + modal wygranej)

- **Zadanie Linear:** [SUP-25](https://linear.app/superfarmer-lite-lm/issue/SUP-25/sprawdzanie-warunku-zwyciestwa-po-handlu-i-rzucie-koscmi-strategia) — *Sprawdzanie warunku zwycięstwa po handlu i rzucie kośćmi (strategia trybu gry + modal wygranej)*
- **Branch:** `sup-25`
- **Atomowość PR:** Tak — 1 spójny PR (5 plików produkcyjnych + testy Unit/Feature PHPUnit).

---

## Cel i zakres

Zaimplementowanie sprawdzania warunku zwycięstwa (komplet 5 gatunków hodowlanych: `rabbit`, `sheep`, `pig`, `cow`, `horse` ≥ 1, bez wymogu psów obronnych) po zakończeniu akcji handlu (`trade`) oraz rzutu kośćmi (`roll`), z rozstrzygnięciem wyniku przez wzorzec strategii (`GameModeStrategy` / `SinglePlayerStrategy`) oraz wyświetleniem modala z gratulacjami w widoku partii po wygranej w trybie Single Player.

---

## Lista plików do utworzenia / modyfikacji

1. **`app/Domain/Game/DTO/GameState.php`** *(modyfikacja)*
   - Dodać stałą z wymaganymi gatunkami hodowlanymi lub jawnie sprawdzać komplet 5 gatunków:
     ```php
     public const VICTORY_ANIMALS = [
         Animal::Rabbit,
         Animal::Sheep,
         Animal::Pig,
         Animal::Cow,
         Animal::Horse,
     ];
     ```
   - Dodać metodę domenową:
     ```php
     /**
      * Determine whether the given seat owns at least one of every farm animal required to win.
      */
     public function hasWinningHerd(int $seat): bool
     ```
     - Wywołuje `$this->assertSeatExists($seat)` (spójnie z `herdCount()`).
     - Zwraca `true` tylko wtedy, gdy dla każdego z `Rabbit`, `Sheep`, `Pig`, `Cow`, `Horse` liczba w stadzie `>= 1`.
     - Ignoruje `Animal::SmallDog` i `Animal::BigDog`.

2. **`app/Domain/Game/Strategies/GameModeStrategy.php`** *(modyfikacja)*
   - Rozszerzyć interfejs o metodę rozstrzygania zwycięstwa:
     ```php
     /**
      * Check and apply the win condition for the given player according to mode rules.
      *
      * Returns true when victory ended the game (stopping further phase/turn transitions).
      */
     public function resolveVictory(Game $game, GamePlayer $player): bool;
     ```

3. **`app/Domain/Game/Strategies/SinglePlayerStrategy.php`** *(modyfikacja)*
   - Zaimplementować `resolveVictory(Game $game, GamePlayer $player): bool`:
     - Hydratuje `$state = GameState::fromArray($game->state ?? [])`.
     - Jeśli `! $state->hasSeat($player->seat)` lub `! $state->hasWinningHerd($player->seat)` → zwraca `false`.
     - W przeciwnym razie (wykonuje się wewnątrz istniejącej `DB::transaction()` z `lockForUpdate()` z `AdvancePhaseAction`):
       - Dopisuje wpis o zwycięstwie do logu zdarzeń w `games.state`:
         ```php
         $state->appendLog([
             'turn' => $game->turn_count,
             'seat' => $player->seat,
             'type' => 'win',
             'summary' => "Tura {$game->turn_count} (Miejsce {$player->seat}): Zwycięstwo! Skompletowano całe stado.",
         ]);
         ```
       - Aktualizuje `$game`:
         - `'status' => GameStatus::Finished`
         - `'state' => $state->toArray()`
         - *(nie zmienia `phase` ani `turn_count`)*
       - Aktualizuje `$player`:
         - `'result' => GameResult::Win`
       - Zwraca `true`.

4. **`app/Domain/Game/Phases/TradePhaseHandler.php`** *(modyfikacja)*
   - Wstrzyknąć `GameModeStrategyResolver` w konstruktorze obok `TradeService` (wszystkie dotychczasowe użycia przechodzą przez kontener DI w `GamePhaseResolver`).
   - Po wykonaniu `$this->tradeService->trade($game, $player, $give, $receive)`:
     - **Ważne:** wywołać `$game->refresh()` przed `resolveVictory()`, ponieważ `TradeService::trade()` aktualizuje osobny model `$lockedGame` pobrany przez `lockForUpdate()`, a `$game` w `TradePhaseHandler` ma wtedy jeszcze stary `state` w pamięci (natomiast zewnętrzna transakcja z `AdvancePhaseAction` nadal trzyma blokadę).
     - Wywołać `$this->strategyResolver->resolve($game->mode)->resolveVictory($game, $player)`.
     - Jeśli `resolveVictory()` zwróci `true`, partia zostaje oznaczona jako `Finished` (z wynikiem `Win`) — nie ma dalszego przejścia do fazy `Roll` ani nowej tury.
   - Dla `skip()` nie ma potrzeby sprawdzać zwycięstwa (stado nie ulega zmianie), ale `TradeService::skip()` pozostaje bez zmian.

5. **`app/Domain/Game/Phases/RollPhaseHandler.php`** *(modyfikacja)*
   - Po wykonaniu `$this->rollService->roll($game, $player)`:
     - **Ważne:** wywołać `$game->refresh()` przed `resolveVictory()` (z tego samego powodu co w `TradePhaseHandler` — `RollService::roll()` aktualizuje własny `$lockedGame`).
     - Pobrać strategię `$strategy = $this->strategyResolver->resolve($game->mode)`.
     - Zastąpić dotychczasowy komentarz `// NOTE: Once win-condition checks are introduced...` sprawdzeniem:
       ```php
       if ($strategy->resolveVictory($game, $player)) {
           return;
       }

       $strategy->endTurn($game, $player);
       ```

6. **`resources/views/pages/games/⚡show.blade.php`** *(modyfikacja)*
   - Dodać helper widoku (cienka warstwa UI oparta o enumy):
     ```php
     public function hasWonSinglePlayer(): bool
     {
         return $this->game->mode === GameMode::Single
             && $this->game->status === GameStatus::Finished
             && $this->currentPlayer->result === GameResult::Win;
     }
     ```
     *(Zaimportować `App\Domain\Game\Enums\GameMode` i `App\Domain\Game\Enums\GameResult`.)*
   - Gdy `$this->hasWonSinglePlayer()` jest `true`, wyrenderować modal z gratulacjami:
     - Oparty o Alpine.js (`x-data="{ showVictoryModal: true }"`, `x-show="showVictoryModal"`, `x-cloak`, `x-on:keydown.escape.window="showVictoryModal = false"`), aby:
       - wyświetlał się automatycznie od razu po zwycięskiej akcji (redirect PRG na `games.show`) **oraz** po odświeżeniu strony dla wygranej partii,
       - pozwalał graczowi zamknąć modal i obejrzeć końcową planszę.
     - Atrybut `data-test="victory-modal"` na kontenerze modala.
     - Polska zawartość:
       - nagłówek z gratulacjami (np. `Gratulacje! Wygrałeś!`),
       - informacja o skompletowaniu całego stada (wszystkich 5 gatunków hodowlanych),
       - liczba rozegranych tur: `{{ $game->turn_count }}`,
       - przycisk powrotu do lobby: `<flux:button href="{{ route('lobby') }}" variant="primary" data-test="victory-lobby-link">Wróć do lobby</flux:button>`,
       - przycisk zamknięcia modala (np. `Zobacz planszę`, `data-test="close-victory-modal"`).
     - Istniejące `canAct()` i `canAbandon()` już zwracają `false` dla `GameStatus::Finished`, więc przyciski akcji handlu, rzutu i opuszczenia gry są automatycznie ukryte w UI, a `AdvancePhaseAction` blokuje kolejne żądania `POST /games/{code}/action` po stronie domeny.

---

## Wpływ na bazę danych i współbieżność

- **Migracje:** Nie wymagane — istniejące kolumny `games.status` (`finished`), `game_players.result` (`win`) oraz `games.state` (`JSONB`) pokrywają całe wymaganie.
- **Transakcje i blokady:**
  - `AdvancePhaseAction::execute()` już otacza całą obsługę fazy (`TradePhaseHandler` / `RollPhaseHandler`) jedną `DB::transaction()` z `lockForUpdate()` na rekordzie `games`.
  - Wywołania `$game->refresh()` w `TradePhaseHandler` i `RollPhaseHandler` czytają zaktualizowany wiersz wewnątrz tej samej transakcji (blokada nie jest zwalniana), zanim `SinglePlayerStrategy::resolveVictory()` oceni stado i zapisze `status = finished`, `result = win` oraz wpis w `log`.
  - Kolejne równoległe lub spóźnione żądania `POST /games/{code}/action` po wygranej natychmiast trafiają na `ensureInProgress()` (`CannotAdvancePhaseException::forStatus(GameStatus::Finished)`).
- **Struktura `games.state` (`JSONB`):**
  - Nowy typ wpisu w `games.state['log']`:
    ```json
    {
      "turn": 12,
      "seat": 1,
      "type": "win",
      "summary": "Tura 12 (Miejsce 1): Zwycięstwo! Skompletowano całe stado."
    }
    ```

---

## Plan testów w PHPUnit (Checklist przypadków brzegowych)

### `tests/Unit/Domain/Game/GameStateTest.php` *(modyfikacja)*
- [ ] `test_has_winning_herd_returns_true_with_all_five_farm_animals_without_dogs()` — po 1 sztuce `Rabbit`, `Sheep`, `Pig`, `Cow`, `Horse` oraz `0` `SmallDog` / `BigDog` → `true`.
- [ ] `test_has_winning_herd_returns_false_when_any_required_species_is_missing()` — pętla po wszystkich 5 gatunkach hodowlanych: brak dokładnie jednego gatunku (nawet gdy gracz ma psy obronne) → `false`.

### `tests/Unit/Domain/Game/SinglePlayerStrategyTest.php` *(modyfikacja)*
- [ ] `test_resolve_victory_marks_game_finished_player_win_and_logs_event()` — pełne stado (bez psów) → zwraca `true`, `status = GameStatus::Finished`, `result = GameResult::Win`, wpis `type === 'win'` w `log`, `phase` i `turn_count` bez zmian.
- [ ] `test_resolve_victory_returns_false_and_does_not_mutate_state_when_herd_incomplete()` — brak choćby jednego gatunku → zwraca `false`, `status = InProgress`, `result = null`, `log` bez wpisu `win`.

### `tests/Feature/Game/TurnLoopTest.php` *(lub nowy dedykowany `tests/Feature/Game/WinConditionTest.php`)*
- [ ] `test_trade_completing_winning_herd_finishes_game_with_win_and_does_not_advance_to_roll()` — `POST /games/{code}/action` z wymianą dającą ostatni brakujący gatunek (np. `2 cow -> 1 horse` albo `6 rabbit -> 1 sheep` gdy reszta już jest) → redirect na `games.show`, `status = Finished`, `result = Win`, `phase` pozostaje `Trade`, `turn_count` bez zmian, wpis `trade` oraz `win` w `log`.
- [ ] `test_roll_completing_winning_herd_finishes_game_with_win_and_does_not_advance_turn()` — rzut kośćmi (zmockowany `DiceRoller`) uzupełniający brakujący gatunek → `status = Finished`, `result = Win`, `phase` pozostaje `Roll`, `turn_count` bez zmian, wpis `roll` oraz `win` w `log`.
- [ ] `test_roll_with_predator_removing_required_species_does_not_trigger_win()` — w stadzie są np. `rabbit`, `pig`, `cow`, `horse` + `sheep`, wyrzut `sheep` + `wolf` (bez `BigDog`) najpierw rozmnaża owce, potem wilk zjada owce/świnie/krowy → gra **nie** kończy się wygraną (`status = InProgress`, `result = null`, następna tura `turn_count + 1`).
- [ ] `test_win_does_not_require_small_dog_or_big_dog()` — wygrana po handlu / rzucie z `small_dog = 0` i `big_dog = 0`.
- [ ] `test_subsequent_actions_are_blocked_after_victory()` — po wygranej kolejny `POST /games/{code}/action` (zarówno handel jak i rzut) zwraca redirect z `session('error')` i nie zmienia `status`, `result`, `phase`, `turn_count` ani `state`.
- [ ] `test_game_board_renders_victory_modal_only_for_won_single_player_game()` —
  - dla `Single` + `Finished` + `Win`: obecność `data-test="victory-modal"`, gratulacji, liczby tur (`turn_count`), `data-test="victory-lobby-link"` z `href` na `route('lobby')`, `data-test="close-victory-modal"` oraz brak `trade-form`, `roll-dice-button`, `open-abandon-game-modal`;
  - po ponownym `GET /games/{code}` (symulacja odświeżenia strony): modal nadal renderuje się jako domyślnie widoczny (`showVictoryModal: true`);
  - dla `InProgress` lub `Abandoned` (`Loss`): brak `data-test="victory-modal"`.

---

## Niejasności / Pytania przed startem (opcjonalnie)

1. **Zachowanie `phase` po wygranej:** Plan zakłada, że po wygranej `games.phase` pozostaje na fazie, w której padło zwycięstwo (`trade` po wygranej handlu, `roll` po wygranej rzucie), a `turn_count` nie jest zwiększany — co dokładnie odpowiada wymaganiu z SUP-25 (*„nie przełączaj gry do kolejnej fazy/tury”*).
2. **Wygrana w trakcie `trade` przy `skip()`:** `TradePhaseHandler` wywołuje `resolveVictory()` tylko po `trade()` (pominięcie wymiany nie zmienia stada). Jeśli stado z jakiegoś powodu już było kompletne (np. test/seed), pominięcie nie zmienia stanu — czy to zachowanie jest OK? *(Rekomendowane: tak.)*

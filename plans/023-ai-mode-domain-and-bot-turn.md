# Plan 023: Domena trybu AI (`BotDifficulty`, `AiGameStrategy`, `BotTurnService`, `RunBotTurnAction`)

- **Zadanie Linear:** [SUP-44](https://linear.app/superfarmer-lite-lm/issue/SUP-44/m5-01a-domena-trybu-ai-botdifficulty-aigamestrategy-botturnservice) (subtask [SUP-39](https://linear.app/superfarmer-lite-lm/issue/SUP-39/m5-01-grywalny-tryb-ja-vs-1-bot-mvp-pionowe-z-modala-nowa-gra), część 1/2 — backend/domena)
- **Status:** Zaimplementowano
- **Branch:** `sup-44` (część 2/2 to `SUP-45` / `plans/024-ai-mode-modal-and-board-loop.md`)
- **Rozmiar PR:** 5 plików produkcyjnych + testy PHPUnit

> [!NOTE]
> Zadanie `SUP-39` zostało podzielone na 2 atomowe PR-y zgodnie z limitem ~3–5 plików produkcyjnych na PR:
> 1. **Ten plan (`023`)** dostarcza wyłącznie warstwę domenową (enum `BotDifficulty`, strategię `AiGameStrategy` zarejestrowaną w `GameModeStrategyResolver`, serwis `BotTurnService` oraz transakcyjną akcję `RunBotTurnAction`).
> 2. **Kolejny plan (`024`)** odblokowuje tryb `ai` w `StoreGameRequest` i modalu „Nowa gra” w `/lobby` oraz automatycznie wyzwala turę bota na planszy `/games/{code}`.

## Cel i zakres

Umożliwienie tworzenia i rozgrywania tur trybu `GameMode::Ai` w warstwie domenowej `app/Domain/Game/` z reużyciem istniejącej logiki faz (`TradePhaseHandler`, `RollPhaseHandler`) oraz rotacji kolejki z `PvpGameStrategy`, bez zmiany zachowania formularzy HTTP ani widoków UI.

## Lista plików do utworzenia / modyfikacji

### Nowe pliki
1. `app/Domain/Game/Enums/BotDifficulty.php`
   - Backed string enum zgodny z konwencją `app/Domain/Game/Enums/`.
   - Przypadek na start: `case Easy = 'easy';`
   - Metoda `public function label(): string` zwracająca `'Łatwy'`.

2. `app/Domain/Game/Strategies/AiGameStrategy.php`
   - Implementuje `GameModeStrategy`.
   - Kompozycja: wstrzykuje `private readonly PvpGameStrategy $pvpStrategy` w konstruktorze (brak duplikacji logiki kolejki/zwycięstwa).
   - `public function mode(): GameMode` → `GameMode::Ai`
   - `public function initialStatus(): GameStatus` → `GameStatus::InProgress`
   - `public function initialState(): array` → `GameState::initial([1, 2])->toArray()` (pełny bank + startowy królik dla gracza na miejscu 1 oraz bota na miejscu 2).
   - `public function createPlayers(Game $game, User $creator): void`:
     - miejsce `1`: `user_id => $creator->id`, `is_ai => false`, `result => null`
     - miejsce `2`: `user_id => null`, `is_ai => true`, `result => null`
   - `public function abandon(Game $game, GamePlayer $player): void`:
     - na start deleguje do `$this->pvpStrategy->abandon($game, $player)` (zwraca zwierzęta do banku, bot otrzymuje `Win`, gra przechodzi w `Finished`). *Patrz sekcja „Pytania przed startem”.*
   - `public function resolveVictory(Game $game, GamePlayer $player): bool` → delegacja do `$this->pvpStrategy->resolveVictory($game, $player)`.
   - `public function endTurn(Game $game, GamePlayer $player): void` → delegacja do `$this->pvpStrategy->endTurn($game, $player)`.

3. `app/Domain/Game/Services/BotTurnService.php`
   - Serwis domenowy dla ruchu bota (MVP `Easy`: bez wymian, wyłącznie pominięcie wymiany i rzut kośćmi).
   - Konstruktor wstrzykuje:
     - `private readonly TradePhaseHandler $tradePhaseHandler`
     - `private readonly RollPhaseHandler $rollPhaseHandler`
   - `public function playTurn(Game $game, GamePlayer $botPlayer): void`:
     - Weryfikuje, że `$botPlayer->is_ai === true` oraz `$game->current_seat === $botPlayer->seat` (w przeciwnym razie rzuca `CannotAdvancePhaseException`).
     - Jeśli `$game->phase === TurnPhase::Trade`, wywołuje `$this->tradePhaseHandler->handle($game, $botPlayer, ['skip' => true])` i robi `$game->refresh()`.
     - Jeśli `$game->status === GameStatus::InProgress && $game->phase === TurnPhase::Roll && $game->current_seat === $botPlayer->seat`, wywołuje `$this->rollPhaseHandler->handle($game, $botPlayer)`.
   - Reużywa w 100% `TradeService::skip()`, `RollService::roll()`, `resolveVictory()` i `endTurn()` — zero duplikacji zasad gry i pełny zapis do `games.state['log']` oraz `last_roll` z `seat` i `turn`.

4. `app/Domain/Game/Actions/RunBotTurnAction.php`
   - Używa traita `LocksGameAndPlayer`.
   - Konstruktor wstrzykuje `private readonly BotTurnService $botTurnService`.
   - `public function execute(Game $game, User $user): bool`:
     - Wykonuje się w `DB::transaction()`.
     - Stała kolejność sprawdzeń po blokadzie wiersza:
       1. `$lockedGame = $this->lockGame($game->id);` (`lockForUpdate()`)
       2. `$this->findAuthorizedPlayer($lockedGame, $user);` (rzuca `AuthorizationException` dla nieuczestnika → `403`)
       3. Jeśli `$lockedGame->mode !== GameMode::Ai` lub `$lockedGame->status !== GameStatus::InProgress`, zwraca `false` (idempotentny no-op).
       4. Pobiera aktywnego gracza na miejscu `$lockedGame->current_seat` (`$lockedGame->players()->where('seat', $lockedGame->current_seat)->first()`).
       5. Jeśli brak gracza, `! $activePlayer->is_ai` lub `$activePlayer->result !== null`, zwraca `false` (idempotentny no-op — bezpieczne przy podwójnym wywołaniu lub wyścigu).
       6. Wywołuje `$this->botTurnService->playTurn($lockedGame, $activePlayer);`
       7. Zwraca `true`.

### Modyfikowane pliki
5. `app/Domain/Game/Strategies/GameModeStrategyResolver.php`
   - Wstrzykuje `AiGameStrategy $aiGameStrategy` w konstruktorze i rejestruje `$this->register($aiGameStrategy)`.

6. `tests/Feature/Game/CreateGameTest.php`
   - Aktualizacja `test_game_mode_strategy_resolver_resolves_single_and_pvp_and_throws_for_ai()` → weryfikuje, że `resolve(GameMode::Ai)` zwraca instancję `AiGameStrategy`.
   - Uwaga: `test_direct_http_request_with_ai_mode_is_rejected_with_422()` pozostaje bez zmian w tym PR (odblokowanie HTTP następuje w planie `024`).

### Uwaga o architekturze strategii bota
Wymaganie `SUP-39` wspomina o docelowym podziale `BotDecisionStrategy` / `BotStrategyResolver`. W tym MVP bot nie podejmuje jeszcze decyzji o wymianach, dlatego celowo odkładamy te klasy do kolejnego zadania M5 (np. `M5-02` przy dodawaniu trudności `Medium`/wymian AI), aby nie tworzyć pustych abstrakcji przed ich realnym użyciem i utrzymać mały rozmiar PR.

## Wpływ na bazę danych i współbieżność

- **Nowa migracja:** **NIE.**
  - Kolumna `games.mode` obsługuje już wartość `'ai'` (`GameMode::Ai`).
  - Tabela `game_players` posiada już `user_id` (nullable) oraz `is_ai` (`boolean`, default `false`).
  - Kolumna `games.state` (`JSONB`) obsługuje dowolne numery miejsc (`herds[1]`, `herds[2]`), `bank`, `last_roll` (`seat`, `turn`) oraz `log`.
- **Transakcyjność i blokady:**
  - `CreateGameAction` (bez zmian) tworzy partię AI i obu graczy w jednej `DB::transaction()`.
  - `RunBotTurnAction` używa `DB::transaction()` oraz `lockForUpdate()` przez `LocksGameAndPlayer`. Zagnieżdżone `DB::transaction()` w `TradeService::skip()` i `RollService::roll()` działają w PostgreSQL jako savepointy i trzymają ten sam lock na wierszu `games`.

## Plan testów w PHPUnit (PostgreSQL `flock_and_roll_test`)

> [!IMPORTANT]
> Repozytorium używa **PHPUnit 12** (nie Pesta — patrz `composer.json` i skill `feature-testing-phpunit`). Wszystkie testy muszą dziedziczyć po `Tests\TestCase` i używać `RefreshDatabase`.

### Nowe testy jednostkowe
1. `tests/Unit/Domain/Game/AiGameStrategyTest.php`
   - `test_bot_difficulty_easy_provides_polish_label()`
   - `test_mode_initial_status_and_initial_state_cover_two_seats()` (sprawdza `GameMode::Ai`, `GameStatus::InProgress`, `bank.rabbit === 58`, `herds[1].rabbit === 1`, `herds[2].rabbit === 1`)
   - `test_create_players_seeds_human_seat_1_and_bot_seat_2()` (`is_ai: false` dla usera, `user_id: null` i `is_ai: true` dla bota)
   - `test_end_turn_rotates_between_seat_1_and_seat_2_and_increments_turn_on_wrap()`
   - `test_resolve_victory_marks_bot_win_and_human_loss_when_bot_completes_herd()`

### Nowe testy integracyjne
2. `tests/Feature/Game/RunBotTurnActionTest.php`
   - `test_bot_executes_skip_trade_and_roll_and_returns_turn_to_human()` (happy path: z `current_seat=2, phase=trade, turn_count=1` przechodzi na `current_seat=1, phase=trade, turn_count=2`, zapisuje `last_roll` z `seat=2, turn=1` oraz wpisy w `state['log']`)
   - `test_bot_can_win_on_its_roll_and_finish_game()` (wymuszony rzut przez bindowanie `DiceRoller` w kontenerze; `status=finished`, bot `Win`, człowiek `Loss`)
   - `test_run_bot_turn_returns_false_when_it_is_human_turn()` (idempotentny no-op, brak zmian w `state` i `turn_count`)
   - `test_run_bot_turn_returns_false_for_inactive_statuses()` (wszystkie nieaktywne: `Waiting`, `Finished`, `Abandoned` — brak zmian w `state` i `result`)
   - `test_run_bot_turn_returns_false_for_non_ai_game_mode()` (np. `Pvp` z `current_seat=2`)
   - `test_run_bot_turn_throws_authorization_exception_for_non_participant()`
   - `test_bot_turn_preserves_animal_pool_invariants_with_predators_and_breeding()` (np. wilk + rozmnażanie w kolejności breeding -> predators)

### Aktualizacja istniejących testów
- `tests/Feature/Game/CreateGameTest.php`: `test_game_mode_strategy_resolver_resolves_single_and_pvp_and_throws_for_ai()` → `test_game_mode_strategy_resolver_resolves_single_pvp_and_ai()`.

## Niejasności / Pytania przed startem

1. **Opuszczenie gry AI przez człowieka (`abandon`):** Domyślnie w tym planie delegujemy `abandon()` do `PvpGameStrategy`, co oznacza `status=finished`, człowiek=`Loss`, bot=`Win`. Czy wolisz tak, czy raczej jak w trybie `Single` (`status=abandoned`, człowiek=`Loss`, bot=`null`)?

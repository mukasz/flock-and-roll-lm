---
name: game-domain-patterns
description: Wzorce architektury domenowej w app/Domain/Game/ (Actions, Strategies, Phases, Enums, Exceptions) — używaj przy dodawaniu nowych trybów gry, faz tury, akcji domenowych i wyjątków.
source_pr: "#11, #12, #13, #14, #25, #26, #27, #30, #33, #35"
---

# Wzorce domeny gry (`app/Domain/Game/`)

## Kiedy stosować
- Tworzenie lub rozszerzanie klas w `app/Domain/Game/` (`Actions/`, `Strategies/`, `Phases/`, `Enums/`, `Exceptions/`).
- Dodawanie nowego trybu gry (`ai`, `pvp`), nowej fazy tury lub nowej akcji użytkownika na partii.
- Implementacja planów z katalogu `plans/` dotykających zasad rozgrywki.

## Wzorzec (Zalecane)
1. **Podział katalogów:**
   - `Actions/` – cienkie orkiestratory transakcyjne reużywające trait `Actions\Concerns\LocksGameAndPlayer`.
   - `Strategies/` – interfejs `GameModeStrategy`, implementacje (`SinglePlayerStrategy`, `PvpGameStrategy`, `AiGameStrategy`) oraz `GameModeStrategyResolver` z mapą indeksowaną po `$strategy->mode()->value`.
   - `Phases/` – interfejs `GamePhaseHandler`, handlery faz (`TradePhaseHandler`, `RollPhaseHandler`) oraz `GamePhaseResolver` używający `match ($phase)`.
   - `Enums/` – backed string enums z `label(): string` (polskie etykiety UI) i regułami domenowymi jako jedno źródło prawdy (np. `GameStatus::isActive()`, `Animal::downgradeTarget()`, `Animal::guardDogs()`, `BotDifficulty`).
   - `Exceptions/` – wyjątki dziedziczące po `\DomainException` z dedykowanymi fabrykami statycznymi (`forMode()`, `forStatus()`, `notPlayerTurn()`, `playerAlreadyFinished()`, `playerAlreadyAbandoned()`, `invalidDowngrade()`).
2. **Kompozycja zamiast duplikacji:**
   - `AiGameStrategy` komponuje `PvpGameStrategy`, a `BotTurnService` reużywa `TradePhaseHandler` i `RollPhaseHandler` (zachowując kolejność rozmnażania przed drapieżnikami, zwycięstwo przed `endTurn()`, limity banku oraz wpisy w `log` i `last_roll`).
   - Brak `if`/`switch` po `GameMode` i `TurnPhase` w akcjach — zawsze deleguj do `GameModeStrategyResolver` lub `GamePhaseResolver`.
3. **Cykl życia miejsc w PvP/AI i gotowość na rotację:**
   - W `games.state['last_roll']` zapisuj także `seat` i `turn`.
   - Warunek zwycięstwa rozstrzygaj **przed** wywołaniem `strategy->endTurn()`, aby `endTurn()` odpowiadało wyłącznie za rotację tury (`current_seat` / `turn_count`).
   - Przy opuszczeniu stołu używaj `GameState::removeSeat()` (zwraca wszystkie zwierzęta, w tym konie i psy, do banku). W poczekalni (`Waiting`) usuwaj rekord gościa z `game_players` zamiast ustawiać `Loss` (PR #26); w trakcie partii (`InProgress`) obsłuż walkower (`count === 1` → `Finished` + `Win` + `log` `type: 'win'`) i wyznaczaj kolejne aktywne miejsce cyklicznie przez `nextSeatAfter()` (PR #30).
4. **Reguły handlu:**
   - Rozmienianie zwierząt hodowlanych w dół ograniczaj do kanonicznych par z `Animal::downgradeTarget()` (`1× Koń → 2× Krowa`, `1× Krowa → 3× Świnia`, `1× Świnia → 2× Owca`, `1× Owca → 6× Królik`), zachowując wymiany w górę i psy stróżujące bez zmian (PR #35).

## Czego unikać (Lekcje z Code Review)
- **Duplikaty nazw z Lineara:** Zawsze sprawdź istniejący kod w `app/Domain/Game/` przed utworzeniem nowego enumu lub strategii (`TurnPhase`, nie `GamePhase`; `SinglePlayerStrategy`, nie `SingleModeStrategy`).
- **Powielanie `lockGame()` / `findAuthorizedPlayer()`:** Zawsze używaj traita `LocksGameAndPlayer` zamiast kopiować metody między akcjami (PR #13, #33).
- **Reużywanie błędnych komunikatów wyjątków:** Nie rzucaj `CannotAdvancePhaseException::notPlayerTurn()` dla sytuacji typu `! $botPlayer->is_ai` — używaj dedykowanej metody fabrykującej (PR #33).
- **Blokowanie miejsca w poczekalni PvP:** Gość opuszczający `Waiting` nie powinien dostawać `GameResult::Loss` ani blokować slotu (PR #26).
- **Brak obsługi `UnsupportedGameModeException`:** Przy odblokowywaniu kolejnych trybów złap ten wyjątek w kontrolerze i zwróć czytelny błąd/redirect (PR #13).
- **Pominięty `games.state['log']`:** Każda mutacja stanu partii (w tym opuszczenie poczekalni i walkower) musi dopisywać wpis do `games.state['log']` (PR #12, #13, #25, #30).

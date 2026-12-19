---
name: game-domain-patterns
description: Wzorce architektury domenowej w app/Domain/Game/ (Actions, Strategies, Phases, Enums, Exceptions) — używaj przy dodawaniu nowych trybów gry, faz tury, akcji domenowych i wyjątków.
source_pr: "#11, #12, #13, #14"
---

# Wzorce domeny gry (`app/Domain/Game/`)

## Kiedy stosować
- Tworzenie lub rozszerzanie klas w `app/Domain/Game/` (`Actions/`, `Strategies/`, `Phases/`, `Enums/`, `Exceptions/`).
- Dodawanie nowego trybu gry (`ai`, `pvp`), nowej fazy tury lub nowej akcji użytkownika na partii.
- Implementacja planów z katalogu `plans/` dotykających zasad rozgrywki.

## Wzorzec (Zalecane)
1. **Podział katalogów:**
   - `Actions/` – cienkie orkiestratory transakcyjne (np. `CreateGameAction`, `AbandonGameAction`, `AdvancePhaseAction`).
   - `Strategies/` – interfejs `GameModeStrategy`, implementacje (np. `SinglePlayerStrategy`) oraz `GameModeStrategyResolver` z mapą indeksowaną po `$strategy->mode()->value`.
   - `Phases/` – interfejs `GamePhaseHandler`, handlery faz (`TradePhaseHandler`, `RollPhaseHandler`) oraz `GamePhaseResolver` używający `match ($phase)`.
   - `Enums/` – backed string enums z `label(): string` (polskie etykiety UI) i małymi helperami domenowymi (np. `GameStatus::isActive()`).
   - `Exceptions/` – wyjątki dziedziczące po `\DomainException` z fabrykami statycznymi (`forMode()`, `forStatus()`, `notPlayerTurn()`, `playerAlreadyFinished()`).
2. **Brak `if`/`switch` po `GameMode` i `TurnPhase` w akcjach:**
   - Akcja domenowa zawsze deleguje decyzje do `GameModeStrategyResolver` lub `GamePhaseResolver`.
3. **Gotowość pod tryby PvP/AI:**
   - W `games.state['last_roll']` zapisuj także `seat` i `turn`.
   - Warunek zwycięstwa rozstrzygaj **przed** wywołaniem `strategy->endTurn()`, aby `endTurn()` odpowiadało wyłącznie za rotację tury (`current_seat` / `turn_count`).

## Czego unikać (Lekcje z Code Review)
- **Duplikaty nazw z Lineara:** Zawsze sprawdź istniejący kod w `app/Domain/Game/` przed utworzeniem nowego enumu lub strategii (np. używamy `TurnPhase`, nie `GamePhase`; `SinglePlayerStrategy`, nie `SingleModeStrategy`).
- **Powielanie `lockGame()` / `findAuthorizedPlayer()`:** Przy kolejnej akcji domenowej wydziel wspólny helper/repozytorium zamiast kopiować metody z `AbandonGameAction` i `AdvancePhaseAction` (PR #13).
- **Brak obsługi `UnsupportedGameModeException`:** Przy odblokowywaniu kolejnych trybów złap ten wyjątek w kontrolerze i zwróć czytelny błąd/redirect (PR #13).
- **Pominięty `games.state['log']`:** Po wyjściu z etapu stubów każda mutacja stanu partii powinna dopisywać wpis do `games.state['log']` (PR #12, #13).

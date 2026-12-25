---
name: livewire-flux-thin-ui
description: Konwencje cienkiej warstwy UI w Livewire SFC (resources/views/pages/⚡*.blade.php) i Flux UI — klasyczne formularze POST dla mutacji, helpery widoku oparte o enumy, atrybuty data-test i spójność polskich etykiet.
source_pr: "#4, #11, #12, #13, #14, #25, #28, #29, #30, #32, #34, #35"
---

# Cienka warstwa UI (Livewire SFC + Flux UI)

## Kiedy stosować
- Tworzenie lub edycja komponentów Livewire Single-File (`resources/views/pages/⚡*.blade.php`).
- Dodawanie modali, przycisków akcji, formularzy i komunikatów flash z Flux UI w lobby (`/lobby`) lub na planszy gry (`/games/{code}`).

## Wzorzec (Zalecane)
1. **Odczyt i interaktywne akcje w SFC (lub klasyczny `POST` PRG):**
   - Komponenty Livewire SFC służą do odczytu stanu, filtrowania i nawigacji.
   - Dla prostych formularzy (np. tworzenie gry w lobby) możesz używać klasycznego `<form method="POST" action="{{ route(...) }}">` z `@csrf` do `GameController` (`redirect()` z flash `status`/`error`).
   - Na planszy rozgrywki (`/games/{code}`), gdzie ważny jest brak pełnych przeładowań strony, dopuszczalne są akcje Livewire SFC (`wire:click` / `wire:submit` z `wire:loading.attr="disabled"` i `wire:key`), pod warunkiem że pozostają cienką warstwą UI: autoryzują użytkownika i delegują mutację bezpośrednio do transakcyjnych akcji w `app/Domain/Game/Actions/`.
2. **Autoryzacja w `mount()`:**
   - W `resources/views/pages/games/⚡show.blade.php` sprawdzaj przynależność użytkownika do `game_players` i wywołuj `abort_unless($player instanceof GamePlayer, 403)`.
3. **Helpery widoku delegujące do enumów i eager-loadowanych kolekcji:**
   - Metody typu `canAbandon()`, `canAct()`, `actionLabel()` powinny korzystać z metod enumów (np. `$this->game->status->isActive()` — PR #14) i stałych domenowych (`JoinGameAction::MAX_PLAYERS` — PR #32), bez magicznych liczb.
   - Reużywaj już załadowane kolekcje (np. `winnerPlayer(Collection $players)` na `$tablePlayers` — PR #29) zamiast wykonywać dodatkowe zapytania DB.
   - Dla natychmiastowej walidacji UX w Alpine.js przekazuj metadane prosto z enumów przez `@js(...)` (np. `@js($this->animalDowngradeRules())`, `@js($this->guardDogValues())`), zostawiając autorytatywną walidację po stronie serwisu domenowego (PR #35).
4. **Stabilne selektory `data-test` i spójne etykiety:**
   - Dodawaj atrybuty `data-test="..."` do kluczowych przycisków i paneli (`open-abandon-game-modal`, `confirm-trade-button`, `roll-dice-button`, `last-roll-panel`, `invalid-downgrade-warning`, `mode-ai`, `resume-game-{{ $game->code }}`, `view-game-{{ $game->code }}`).
   - Dla tekstów trybów, statusów i faz używaj `$enum->label()` zamiast wpisywać je ręcznie w Blade.

## Czego unikać (Lekcje z Code Review)
- **Logika biznesowa w SFC:** Żadnych obliczeń rozmnażania, wymian, drapieżników ani bezpośrednich mutacji `games.state` w komponentach Livewire.
- **Rozjazd etykiet UI z enumami:** Nie wpisuj np. `'Z innym graczem'`, gdy `GameMode::Pvp->label()` zwraca `'1v1'` (PR #11).
- **Nieścisłe komunikaty walidacji/modali:** Nie używaj `np.` przy wyczerpującej liście reguł (`invalid-downgrade-warning` — PR #35); pamiętaj, że w partii 2-osobowej opuszczenie gry kończy ją walkowerem (PR #30).
- **Zwracanie pustego stringa zamiast `null`:** W defensywnych helperach odczytu `state` (np. `lastRoll()`) dla niepoprawnych typów zwracaj `null`, nie `''` (PR #13).
- **Założenie, że `runBotTurnIfNeeded()` złapie wyjątek:** UI opiera się na idempotentnym zwrocie `false` z `RunBotTurnAction` — utrzymuj ten kontrakt przy zmianach w `BotTurnService` (PR #34).
- **Niespójna lokalizacja komunikatów:** Komunikaty walidacji i błędów trzymaj spójnie po polsku (w razie użycia tłumaczeń owijaj w `__(...)` — PR #4).

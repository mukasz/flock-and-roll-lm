---
name: livewire-flux-thin-ui
description: Konwencje cienkiej warstwy UI w Livewire SFC (resources/views/pages/⚡*.blade.php) i Flux UI — klasyczne formularze POST dla mutacji, helpery widoku oparte o enumy, atrybuty data-test i spójność polskich etykiet.
source_pr: "#4, #11, #12, #13, #14"
---

# Cienka warstwa UI (Livewire SFC + Flux UI)

## Kiedy stosować
- Tworzenie lub edycja komponentów Livewire Single-File (`resources/views/pages/⚡*.blade.php`).
- Dodawanie modali, przycisków akcji, formularzy i komunikatów flash z Flux UI w lobby (`/lobby`) lub na planszy gry (`/games/{code}`).

## Wzorzec (Zalecane)
1. **Odczyt i interaktywne akcje w SFC (lub klasyczny `POST` PRG):**
   - Komponenty Livewire SFC służą do odczytu stanu, filtrowania i nawigacji.
   - Dla prostych formularzy (np. tworzenie gry w lobby) możesz używać klasycznego `<form method="POST" action="{{ route(...) }}">` z `@csrf` do `GameController` (`redirect()` z flash `status`/`error`).
   - Na planszy rozgrywki (`/games/{code}`), gdzie ważny jest brak pełnych przeładowań strony, dopuszczalne są akcje Livewire SFC (`wire:click` / `wire:submit` z `wire:loading.attr="disabled"` i `wire:key`), pod warunkiem że pozostają cienką warstwą UI: autoryzują użytkownika i delegują mutację bezpośrednio do transakcyjnych akcji w `app/Domain/Game/Actions/` (z `DB::transaction()` + `lockForUpdate()`).
2. **Autoryzacja w `mount()`:**
   - W `resources/views/pages/games/⚡show.blade.php` sprawdzaj przynależność użytkownika do `game_players` i wywołuj `abort_unless($player instanceof GamePlayer, 403)`.
3. **Helpery widoku delegujące do enumów:**
   - Metody typu `canAbandon()`, `canAct()` powinny korzystać z metod enumów (np. `$this->game->status->isActive()` — PR #14), a nie powielać list `in_array(...)` w szablonie.
4. **Stabilne selektory `data-test` i spójne etykiety:**
   - Dodawaj atrybuty `data-test="..."` do kluczowych przycisków i paneli (np. `open-abandon-game-modal`, `confirm-trade-button`, `roll-dice-button`, `last-roll-panel`, `resume-game-{{ $game->code }}`, `view-game-{{ $game->code }}`).
   - Dla tekstów trybów, statusów i faz używaj `$enum->label()` zamiast wpisywać je ręcznie w Blade.

## Czego unikać (Lekcje z Code Review)
- **Logika biznesowa w SFC:** Żadnych obliczeń rozmnażania, wymian, drapieżników ani bezpośrednich mutacji `games.state` w komponentach Livewire.
- **Rozjazd etykiet UI z enumami:** Nie wpisuj np. `'Z innym graczem'`, gdy `GameMode::Pvp->label()` zwraca `'1v1'` (PR #11).
- **Zwracanie pustego stringa zamiast `null`:** W defensywnych helperach odczytu `state` (np. `lastRoll()`) dla niepoprawnych typów zwracaj `null`, nie `''` (PR #13).
- **Niespójna lokalizacja komunikatów:** Komunikaty walidacji i błędów trzymaj spójnie po polsku (w razie użycia tłumaczeń owijaj w `__(...)` — PR #4).

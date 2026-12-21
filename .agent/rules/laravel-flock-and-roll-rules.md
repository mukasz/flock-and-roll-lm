# Architektura i Konwencje Projektu – flock-and-roll-lm

## 1. Stack Technologiczny i Środowisko
- **Backend:** PHP 8.4+, Laravel 13.
- **Frontend:** Blade + Tailwind CSS + **Livewire 4 (Single-File Components / SFC)** + **Flux UI 2** do obsługi planszy gry i lobby oraz klasyczny SSR do pozostałych widoków (landing page, autoryzacja).
- **Baza danych:** PostgreSQL 16 (lokalnie w Docker Compose, produkcyjnie Neon DB). Testy automatyczne uruchamiane są wyłącznie na PostgreSQL (`flock_and_roll_test`), nigdy na SQLite.
- **Testy:** **PHPUnit 12** (`php artisan test`).

## 2. Separacja Warstw (Domain-Driven Design Light)
- **Cała logika biznesowa i zasady gry muszą znajdować się w `app/Domain/Game/`:**
  - `app/Domain/Game/Enums/` – typy wyliczeniowe (`Animal`, `DieFace`, `GameMode`, `GameStatus`, `TurnPhase`).
  - `app/Domain/Game/DTO/` – silnie typowane obiekty transferu danych mapujące kolumnę `games.state` (`JSONB`), np. `GameState`.
  - `app/Domain/Game/Services/` – serwisy domenowe (`TradeService`, `RollService`, `BotTurnService`, `GameSetupService`).
- **Zakaz logiki gry w warstwie prezentacji i HTTP:**
  - Komponenty Livewire (SFC) oraz kontrolery pełnią wyłącznie rolę cienkiej warstwy wejścia/wyjścia: walidują żądanie, autoryzują dostęp gracza do pokoju, wywołują odpowiedni serwis z `app/Domain/Game/Services/` i odświeżają widok.
  - W komponentach Livewire nie wolno obliczać rozmnażania stada, przeliczników wymian ani rozstrzygać ataków drapieżników.

## 3. Model Danych i Współbieżność (PostgreSQL + JSONB)
- **Schemat relacyjny:** `users`, `games`, `game_players` (bez obsługi zespołów/Teams oraz bez weryfikacji e-mail).
- **Transakcyjność i blokady pesymistyczne:**
  - Każda operacja zmieniająca stan rozgrywki (rzut kostkami, wymiana z bankiem, dołączenie gracza do pokoju, tura bota AI) **musi** być wykonana wewnątrz `DB::transaction()` z użyciem `Game::where('id', $gameId)->lockForUpdate()->firstOrFail()`.
- **Spójność stanu (`games.state` JSONB):**
  - Suma zwierząt danego gatunku w banku oraz u wszystkich graczy przy stole nie może przekroczyć puli całkowitej zdefiniowanej w `Animal` (60 królików, 24 owce, 20 świń, 12 krów, 6 koni, 4 małe psy, 2 duże psy).
  - Każda mutacja stanu powinna dopisywać czytelny wpis do historii zdarzeń (`log`) w strukturze `state`.

## 4. Zasady Rozgrywki (Kluczowe Inwarianty)
- **Kolejność faz tury:** `trade` (opcjonalna maksymalnie jedna wymiana z bankiem) -> `roll` (rzut obiema kostkami 12-ściennymi).
- **Kolejność rozmnażania przed drapieżnikami:**
  - Najpierw naliczany jest przychód z pełnych par dla każdego wyrzuconego gatunku hodowlanego: `intdiv($owned + $rolledSymbols, 2)`, ograniczony aktualną dostępnością danego gatunku w banku.
  - Dopiero po rozmnażaniu rozpatrywane są niezależnie ataki Lisa (`fox` na kostce czerwonej – chroni 1 Mały Pies; bez ochrony liczba królików spada do maksymalnie 1) oraz Wilka (`wolf` na kostce zielonej – chroni 1 Duży Pies; bez ochrony traci się owce, świnie i krowy, zachowując króliki, konie i małe psy).
- **Warunek zwycięstwa:** Posiadanie jednocześnie co najmniej 1 królika, 1 owcy, 1 świni, 1 krowy i 1 konia na koniec tury aktywnego gracza (psy obronne nie są wymagane do wygranej).

## 5. Standard Testowania i Jakości Kodu
- Każda nowa klasa lub metoda w `app/Domain/Game/` wymaga odpowiadających testów jednostkowych/integracyjnych w `tests/Unit/Domain/Game/` lub `tests/Feature/Game/` napisanych w **PHPUnit** (klasy dziedziczące po `Tests\TestCase`, metody `test_...()`).
- Testy muszą weryfikować przypadki brzegowe: pusty bank przy rozmnażaniu lub rozmienianiu, jednoczesny wyrzut Wilka i Lisa, ochronę psami obronnymi oraz brak dostępu nieuprawnionego gracza do pokoju PvP.
- Przed zakończeniem zadania uruchom `php artisan test` i upewnij się, że cały zestaw testów przechodzi na zielono.
- Stosuj zasady Clean Code: wydzielaj małe, jednoodpowiedzialnościowe metody (osobne metody dla zapytań bazodanowych, walidacji/asercji biznesowych, tworzenia oraz aktualizacji encji).
- **Git & PR:** Przed wykonaniem `git push` oraz utworzeniem Pull Requesta (`gh pr create`) zawsze poproś użytkownika o zgodę.

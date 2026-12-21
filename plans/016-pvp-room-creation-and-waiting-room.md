# Plan 016: Tworzenie pokoju PvP i poczekalnia (Host)

- **Zadanie Linear:** [SUP-29 — M4-01: Tworzenie pokoju PvP i poczekalnia (Host)](https://linear.app/superfarmer-lite-lm/issue/SUP-29/m4-01-tworzenie-pokoju-pvp-i-poczekalnia-host)
- **Branch:** `sup-29`
- **Baza:** `master` (`aa86e8b`)

## Cel i zakres

Umożliwienie zalogowanemu użytkownikowi utworzenia nowego pokoju wieloosobowego PvP (2–5 graczy) bezpośrednio z `/lobby` poprzez istniejącą akcję `CreateGameAction` oraz nową strategię `PvpGameStrategy` (status `waiting`, host na `seat = 1`, unikalny `code`). Dla gier w statusie `GameStatus::Waiting` widok `/games/{code}` wyświetli ekran poczekalni z listą obecnych graczy, linkiem zaproszenia (`/games/join/{code}`) z przyciskiem „Kopiuj link” (Alpine.js) oraz zablokowanym przyciskiem „Rozpocznij grę” dla hosta.

> **Ocena atomowości:** Zadanie obejmuje **5 plików produkcyjnych + testy** — mieści się w jednym małym, czytelnym Pull Requeście.
> **Uwaga dot. frameworka testów:** Opis w Linearze wspomina o Pest, jednak repozytorium używa **PHPUnit 12** (`extends TestCase`, metody `test_...()`). Wszystkie testy muszą być napisane w PHPUnit na bazie PostgreSQL (`flock_and_roll_test`).

## Lista plików do utworzenia / modyfikacji

### 1. `app/Domain/Game/Strategies/PvpGameStrategy.php` *(nowy plik)*
Implementacja `GameModeStrategy` dla trybu `GameMode::Pvp` (zgodnie z `.agent/skills/game-domain-patterns/SKILL.md`):
- `public function mode(): GameMode` — zwraca `GameMode::Pvp`.
- `public function initialStatus(): GameStatus` — zwraca `GameStatus::Waiting`.
- `public function initialState(): array` — zwraca `GameState::initial([1])->toArray()` (pełny bank + 1 królik startowy dla hosta na miejscu `1`; kolejne miejsca zostaną dodane przy dołączaniu graczy w M4-02).
- `public function createPlayers(Game $game, User $creator): void` — tworzy rekord `GamePlayer` dla twórcy: `user_id => $creator->id`, `seat => 1`, `is_ai => false`, `result => null`.
- `public function abandon(Game $game, GamePlayer $player): void` — w M4-01 (poczekalnia hosta) oznacza grę jako `GameStatus::Abandoned` oraz gracza jako `GameResult::Loss` (spójne z istniejącym `AbandonGameAction`, które akceptuje status `Waiting`).
- `public function resolveVictory(Game $game, GamePlayer $player): bool` — zwraca `false` (warunek zwycięstwa PvP zostanie zaimplementowany w kolejnym zadaniu M4).
- `public function endTurn(Game $game, GamePlayer $player): void` — rzuca `CannotAdvancePhaseException::forStatus($game->status)` (lub `\DomainException`), ponieważ rozgrywka PvP nie jest jeszcze uruchamiana w M4-01.

### 2. `app/Domain/Game/Strategies/GameModeStrategyResolver.php` *(modyfikacja)*
- Wstrzyknięcie `PvpGameStrategy $pvpGameStrategy` w `__construct()` obok `SinglePlayerStrategy` i wywołanie `$this->register($pvpGameStrategy)`.
- Tryb `GameMode::Ai` pozostaje niezarejestrowany (nadal rzuca `UnsupportedGameModeException`).

### 3. `app/Http/Requests/StoreGameRequest.php` *(modyfikacja)*
- Aktualizacja reguły walidacji dla pola `mode`:
  ```php
  'mode' => ['required', 'string', Rule::in([GameMode::Single->value, GameMode::Pvp->value])],
  ```
- Tryb `GameMode::Ai` pozostaje odrzucany błędem `422`.

### 4. `resources/views/pages/⚡lobby.blade.php` *(modyfikacja)*
- Dodanie w nagłówku obok przycisku „Nowa gra” klasycznego formularza `POST` z przyciskiem „Nowa gra PvP”:
  ```blade
  <form method="POST" action="{{ route('games.store') }}">
      @csrf
      <input type="hidden" name="mode" value="{{ GameMode::Pvp->value }}" />
      <flux:button variant="outline" type="submit" icon="users" data-test="create-pvp-game-button">
          Nowa gra PvP
      </flux:button>
  </form>
  ```
- W modalu `create-game` odblokowanie opcji `mode-pvp`: usunięcie `disabled`, usunięcie badge'a „Wkrótce”, ustawienie etykiety z `GameMode::Pvp->label()` oraz krótkiego opisu (`Pokój wieloosobowy dla 2–5 graczy online.`). Opcja `mode-ai` pozostaje `disabled` z badge'em „Wkrótce”.
- Istniejąca tabela gier w `/lobby` już pokazuje gry w statusie `Waiting` (etykieta `Oczekująca`, `isActive() === true`, przycisk `Wznów grę` z `data-test="resume-game-{{ $game->code }}"`).

### 5. `resources/views/pages/games/⚡show.blade.php` *(modyfikacja)*
- **Nowe helpery w klasie komponentu Livewire (cienka warstwa odczytu):**
  - `public function isHost(): bool` — zwraca `$this->currentPlayer->seat === 1`.
  - `public function inviteUrl(): string` — zwraca `url('/games/join/'.$this->game->code)` (**nie używać `route('games.join', ...)`**, ponieważ trasa dołączania powstanie dopiero w M4-02 i wywołanie `route()` rzuciłoby `RouteNotFoundException`).
  - `public function waitingPlayers(): Collection` — zwraca `$this->game->players()->with('user')->orderBy('seat')->get()` (lista graczy posortowana po `seat`).
  - Rozszerzenie `shouldPoll(): bool`, aby odświeżało się także w statusie `GameStatus::Waiting` dla trybu `GameMode::Pvp`:
    ```php
    public function shouldPoll(): bool
    {
        return $this->game->mode === GameMode::Pvp
            && $this->game->status->isActive();
    }
    ```
- **Widok poczekalni dla `$game->status === GameStatus::Waiting`:**
  - W nagłówku kompaktowego paska statusu zachować kod gry, badge statusu (`Oczekująca`) oraz przycisk „Opuść grę” (modal `abandon-game` działa dla `canAbandon() === true`). Przycisk „Bank” i „Tura X” ukryć dla poczekalni.
  - Zamiast planszy (stada, kostek, wymian i strefy przeciwnika) wyrenderować panel `data-test="waiting-room-panel"`:
    - Nagłówek „Poczekalnia” z krótkim opisem pokoju (kod gry, liczba miejsc `{{ $players->count() }} / 5`).
    - Lista obecnych graczy przy stole (`data-test="waiting-players-list"`), każdy wiersz z `data-test="waiting-player-seat-{{ $player->seat }}"`, nazwą użytkownika (`$player->user?->name ?? 'Gracz'`), numerem miejsca (`Miejsce {{ $player->seat }}`) oraz oznaczeniem „Host” dla `seat === 1`.
    - Pole z wygenerowanym linkiem zaproszenia (`$this->inviteUrl()`, `data-test="invite-link-input"`, `readonly`) oraz przyciskiem „Kopiuj link” (`data-test="copy-invite-link-button"`) obsługiwanym przez Alpine.js (`navigator.clipboard.writeText(url)` + krótkotrwały stan `copied = true` ze zmianą etykiety na „Skopiowano!” i bezpiecznym fallbackiem, gdy `clipboard` jest niedostępny).
    - Dla hosta (`$this->isHost()`): przycisk „Rozpocznij grę” (`disabled`, `data-test="start-pvp-game-button"`) wraz z czytelną informacją `Potrzeba co najmniej 2 graczy, aby rozpocząć grę.` (`data-test="min-players-hint"`).

### 6. Testy (PHPUnit 12 + PostgreSQL)
- `tests/Unit/Domain/Game/PvpGameStrategyTest.php` *(nowy)*
- `tests/Feature/Game/PvpWaitingRoomTest.php` *(nowy)*
- `tests/Feature/Game/CreateGameTest.php` *(aktualizacja)* — zmiana testu blokującego `pvp` (teraz blokuje wyłącznie `ai`) oraz testu `GameModeStrategyResolver` dla `Pvp`.
- `tests/Feature/LobbyTest.php` *(aktualizacja)* — aktualizacja `test_lobby_modal_renders_all_modes_with_only_single_enabled` (teraz `single` i `pvp` aktywne, `ai` zablokowane).

## Wpływ na bazę danych i współbieżność

- **Migracje:** **Brak nowej migracji.** Schemat `games` (`code`, `mode`, `status`, `phase`, `turn_count`, `current_seat`, `state` JSONB) oraz `game_players` (`game_id`, `user_id`, `seat`, `is_ai`, `result`) już obsługuje tryb `pvp`, status `waiting` i miejsca `1–5`.
- **Transakcyjność i blokady:**
  - Tworzenie pokoju PvP odbywa się przez istniejące `CreateGameAction::execute()`, które wykonuje `INSERT` gry i gracza wewnątrz `DB::transaction()` z obsługą kolizji unikalnego `code` (`UniqueConstraintViolationException`, max 5 prób).
  - Opuszczenie pokoju w poczekalni odbywa się przez istniejące `AbandonGameAction::execute()` (`DB::transaction()` + `lockForUpdate()`).
  - Nowe metody w `⚡show.blade.php` (`isHost()`, `inviteUrl()`, `waitingPlayers()`) są wyłącznie do odczytu.
- **Struktura `games.state` (`JSONB`):** Bez zmian w schemacie — `GameState::initial([1])` tworzy pełną pulę banku oraz miejsce `"1"` z 1 królikiem startowym.

## Plan testów w PHPUnit (Checklista przypadków brzegowych)

### `tests/Unit/Domain/Game/PvpGameStrategyTest.php`
1. `test_pvp_strategy_returns_expected_mode_status_and_initial_state()` — `GameMode::Pvp`, `GameStatus::Waiting`, bank pomniejszony o 1 królika, miejsce `1` ma 1 królika.
2. `test_pvp_strategy_creates_host_at_seat_one()` — tworzy `GamePlayer` z `seat = 1`, `is_ai = false`, `result = null`.
3. `test_pvp_strategy_abandon_marks_game_abandoned_and_player_loss()`.
4. `test_pvp_strategy_resolve_victory_returns_false()`.
5. `test_pvp_strategy_end_turn_throws_exception_for_waiting_game()`.

### `tests/Feature/Game/PvpWaitingRoomTest.php`
1. `test_lobby_renders_create_pvp_game_button()` — obecność `data-test="create-pvp-game-button"` z formularzem `POST` do `route('games.store')` i `mode=pvp`.
2. `test_authenticated_user_can_create_pvp_room_and_is_redirected_to_waiting_room()` — `POST /games` z `mode=pvp` tworzy grę (`mode = pvp`, `status = waiting`, 6-znakowy unikalny `code`), hosta na `seat = 1` (`is_ai = false`, `result = null`) i przekierowuje na `games.show`.
3. `test_guest_cannot_create_pvp_room()` — przekierowanie do `route('login')`, brak rekordów w DB.
4. `test_created_pvp_room_is_visible_in_lobby_as_active_waiting_game()` — widoczny kod gry, status `Oczekująca`, przycisk `Wznów grę` (`resume-game-{code}`).
5. `test_waiting_room_renders_players_invite_link_copy_button_and_disabled_start_button_for_host()` — sprawdza `waiting-room-panel`, `waiting-player-seat-1`, nazwę hosta, `url('/games/join/'.$game->code)`, `copy-invite-link-button`, `start-pvp-game-button` z atrybutem `disabled`, `min-players-hint`, `wire:poll.2s.visible`, oraz **brak** paneli planszy (`player-herd-panel`, `trade-panel`, `roll-dice-button`).
6. `test_waiting_room_hides_start_button_for_non_host_participant()` — gracz na `seat = 2` widzi obu graczy (posortowanych po `seat`), link zaproszenia, ale **nie** widzi `start-pvp-game-button`.
7. `test_non_participant_cannot_view_pvp_waiting_room()` — zalogowany nieuczestnik dostaje `403 Forbidden`.
8. `test_host_can_abandon_pvp_waiting_room()` — wywołanie `abandon` oznacza grę jako `Abandoned` i hosta jako `Loss`, przekierowuje do `route('lobby')`.
9. `test_single_player_mode_still_works_unchanged()` — utworzenie gry `single` nadal tworzy `status = in_progress` i renderuje pełną planszę (`player-herd-panel`), nie poczekalnię.

### Aktualizacje istniejących testów
- `tests/Feature/Game/CreateGameTest.php`:
  - `test_direct_http_request_with_ai_mode_is_rejected_with_422()` (zaktualizować z pętli `[ai, pvp]` na samo `ai`).
  - `test_game_mode_strategy_resolver_resolves_single_and_pvp_and_throws_for_ai()`.
- `tests/Feature/LobbyTest.php`:
  - `test_lobby_modal_renders_all_modes_with_single_and_pvp_enabled()` — asercja atrybutów `disabled` dla `mode-ai` oraz braku `disabled` dla `mode-single` i `mode-pvp`.

### Weryfikacja końcowa
- Uruchomić `composer ci:check` (`pint --parallel --test`, `phpstan analyse`, `php artisan test`).

## Niejasności / Pytania przed startem

1. **Opcja `mode-pvp` w modalu „Nowa gra”:** Plan zakłada dodanie osobnego przycisku „Nowa gra PvP” w `/lobby` (zgodnie z wymaganiem) **oraz** odblokowanie radio-buttona `mode-pvp` w modalu „Nowa gra”, żeby nie wyświetlać mylącego badge'a „Wkrótce”. Jeśli wolisz zostawić modal bez zmian, daj znać przed startem.
2. **Opuszczenie poczekalni przez hosta:** W M4-01 używamy istniejącego `AbandonGameAction` (`status = Abandoned`, `result = Loss`), co jest spójne z obecnym testem `test_participant_can_abandon_waiting_game`. Docelowa logika anulowania pokoju/opuszczenia stołu przez gościa pojawi się w kolejnych zadaniach M4.

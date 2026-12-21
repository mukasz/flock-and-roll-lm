# Plan 011: Obsługa wymian z bankiem na frontendzie (UI + FormRequest) i domyślnie ukryty widok banku

- **Zadanie Linear:** [SUP-24](https://linear.app/superfarmer-lite-lm/issue/SUP-24/obsluga-wymian-z-bankiem-na-frontendzie-ui-formrequest-i-domyslnie) — *Obsługa wymian z bankiem na frontendzie (UI + FormRequest) i domyślnie ukryty widok banku*
- **Branch:** `sup-24`
- **Atomowość PR:** Tak — 1 mały, spójny PR (3 pliki produkcyjne + testy Feature PHPUnit).

---

## Cel i zakres

Podpięcie zaimplementowanej w SUP-23 (`TradeService` / `TradePhaseHandler`) logiki wymian z bankiem do warstwy HTTP (`GameActionRequest` + `GameController::action()`) oraz formularza na planszy gry (`resources/views/pages/games/⚡show.blade.php`), a także domyślne ukrycie panelu banku z przyciskiem do jego podglądu/schowania.

---

## Lista plików do utworzenia / modyfikacji

1. **`app/Http/Requests/GameActionRequest.php`** *(nowy)*
   - Analogicznie do `app/Http/Requests/StoreGameRequest.php`:
     - `public function authorize(): bool` — zwraca `$this->user() !== null`.
     - `public function rules(): array`:
       - `skip`: `['sometimes', 'boolean']`
       - `give`: `['sometimes', 'array']`
       - `give.*`: `['nullable', 'integer', 'min:0']`
       - `receive`: `['sometimes', 'array']`
       - `receive.*`: `['nullable', 'integer', 'min:0']`
     - `public function withValidator(Validator $validator): void` *(opcjonalnie lub w `rules()`)* — odrzuca nieznane klucze gatunków w `give`/`receive` względem `array_column(Animal::cases(), 'value')` kodem `422` (czytelne polskie komunikaty w `messages()`).
     - `public function actionPayload(): array` *(zwraca `array<string, mixed>`)*:
       - Jeśli `$this->boolean('skip')` i brak niezerowych wartości w `give`/`receive` → zwraca `['skip' => true]`.
       - W przeciwnym razie rzutuje wartości w `give` i `receive` na `int` (ponieważ formularz HTML wysyła liczby jako stringi, a `TradeService::normalizeSide()` wymaga ścisłego `is_int($quantity)`), odfiltrowuje `null` / `''` / `0`.
       - Jeśli obie strony po normalizacji są puste i nie przekazano jawnie `give`/`receive` (np. zwykły klik w fazie `roll`) → zwraca `[]`.
       - Jeśli przesłano formularz wymiany → zwraca `['give' => $give, 'receive' => $receive]`.

2. **`app/Http/Controllers/GameController.php`** *(modyfikacja)*
   - Zmiana sygnatury `action()`:
     ```php
     public function action(GameActionRequest $request, Game $game, AdvancePhaseAction $action): RedirectResponse
     ```
   - Przekazanie `$request->actionPayload()` do `$action->execute($game, $user, $request->actionPayload())`.
   - Rozszerzenie `catch` o wyjątki domenowe wymiany:
     ```php
     } catch (CannotAdvancePhaseException|InvalidTradeException|InsufficientAnimalsException $exception) {
         return redirect()
             ->route('games.show', $game)
             ->with('error', $exception->getMessage());
     }
     ```
     *(Zwraca redirect z polskim komunikatem flash w `session('error')`, bez zmiany stanu i fazy gry.)*

3. **`resources/views/pages/games/⚡show.blade.php`** *(modyfikacja)*
   - **Cienka warstwa UI (bez logiki matematycznej wymian):**
     - W sekcji `@if ($errors->any())` *(nad planszą, obok `session('error')`)* wyświetlić błędy walidacji `FormRequest` z `data-test="game-validation-alert"`.
     - W fazie `TurnPhase::Trade` (`@if ($game->phase === TurnPhase::Trade)`):
       - Zastąpić komunikat zastępczy „Wymiany z bankiem nie są jeszcze dostępne...” formularzem wymiany (`<form method="POST" action="{{ route('games.action', $game) }}">` z `@csrf`, `data-test="trade-form"`).
       - Dwie kolumny: **Oddajesz** (`give[{{ $animal->value }}]`) oraz **Otrzymujesz** (`receive[{{ $animal->value }}]`) z polami `<input type="number" min="0" ...>` i etykietami `{{ $animal->label() }}` (dla czytelności można pokazać obok aktualną liczbę w stadzie gracza przy `give` oraz wartość w królikach `{{ $animal->rabbitValue() }}`).
       - Zachować `old("give.{$animal->value}", 0)` / `old("receive.{$animal->value}", 0)`.
       - Przycisk zatwierdzenia wymiany: `<flux:button variant="primary" type="submit" data-test="confirm-trade-button">Zatwierdź wymianę</flux:button>`.
       - Osobny formularz / przycisk pominięcia handlu: `<form method="POST" action="{{ route('games.action', $game) }}">` z `@csrf`, `<input type="hidden" name="skip" value="1">` oraz `<flux:button variant="ghost" type="submit" data-test="skip-trade-button">Pomiń wymianę</flux:button>`.
     - **Domyślnie ukryty panel banku:**
       - Owinąć sekcję banku w Alpine.js: `x-data="{ showBank: false }"`.
       - Dodać przycisk przełączający:
         ```blade
         <flux:button
             type="button"
             variant="outline"
             size="sm"
             data-test="toggle-bank-button"
             x-on:click="showBank = ! showBank"
             x-bind:aria-expanded="showBank.toString()"
             x-text="showBank ? 'Ukryj bank' : 'Pokaż bank'"
         >
             Pokaż bank
         </flux:button>
         ```
       - Panel `data-test="bank-panel"` ustawić jako `x-show="showBank" x-cloak`, dzięki czemu po załadowaniu strony jest **domyślnie ukryty**, a po kliknięciu przycisku natychmiast się pojawia (bez zbędnego requestu do serwera).
       - Atrybuty `data-test="bank-{{ $animal->value }}"` pozostają w DOM, zachowując spójność z istniejącym testem `CreateGameTest`.

4. **Testy (PHPUnit 12 na PostgreSQL `flock_and_roll_test`)**
   - `tests/Feature/Game/TurnLoopTest.php` *(modyfikacja)*
   - `tests/Feature/Game/CreateGameTest.php` *(drobna aktualizacja asercji widoczności banku)*

---

## Wpływ na bazę danych i współbieżność

- **Migracje:** Nie wymagane — schemat `games` i `game_players` bez zmian.
- **Transakcje i blokady:** Bez zmian w warstwie domenowej — `AdvancePhaseAction`, `TradeService::trade()` oraz `TradeService::skip()` już wykonują mutacje wewnątrz `DB::transaction()` z `lockForUpdate()` na rekordzie `games`.
- **Struktura `games.state` (`JSONB`):** Bez zmian względem SUP-23 (wpisy `trade` i `trade_skip` w `games.state['log']`).

---

## Plan testów w PHPUnit (Checklist przypadków brzegowych)

### `tests/Feature/Game/TurnLoopTest.php`
- [ ] Aktualizacja `test_single_player_completes_full_turn_loop_and_advances_turn_count()` — dotychczas wysyłał niepoprawny payload `['give' => 'rabbit', 'take' => 'sheep']` (który dawniej był ignorowany). Zaktualizować na `['skip' => 1]` (lub pusty payload), aby testował pełną pętlę tury.
- [ ] `test_player_can_execute_upgrade_and_downgrade_trade_via_http()` — `POST /games/{code}/action` z poprawnym payloadem scalania (`give: ['rabbit' => '6'], receive: ['sheep' => '1']` — **jako stringi jak z formularza HTML**) oraz rozmieniania (`1 cow -> 2 pig + 1 sheep + 6 rabbit`); sprawdzenie redirectu, zmiany `phase` na `Roll`, aktualizacji stada/banku i wpisu `trade` w `log`.
- [ ] `test_player_can_skip_trade_via_http()` — `POST /games/{code}/action` z `['skip' => '1']` nie zmienia stada ani banku, loguje `trade_skip` i przechodzi do `TurnPhase::Roll`.
- [ ] `test_invalid_trade_payload_is_rejected_with_validation_errors()` — nie-tablicowe `give`/`receive`, nieznany gatunek, ujemna lub niecałkowita liczba sztuk (w `POST` / `postJson` odpowiednio redirect z błędami sesji / `422`), brak zmian w DB.
- [ ] `test_domain_trade_errors_redirect_with_polish_flash_error()` — nierówny bilans (`InvalidTradeException`), brak zwierząt u gracza (`InsufficientAnimalsException::inHerd`) oraz brak zwierząt w banku (`InsufficientAnimalsException::inBank`) zwracają redirect na `games.show` z `session('error')`, bez zmiany `state` ani `phase`.
- [ ] Aktualizacja `test_board_renders_trade_button_in_trade_phase_and_roll_button_in_roll_phase()` — asercje `trade-form`, `confirm-trade-button`, `skip-trade-button` oraz brak komunikatu „Wymiany z bankiem nie są jeszcze dostępne” w fazie `trade` (i ukrycie ich w fazie `roll`).
- [ ] Aktualizacja `test_board_hides_turn_action_buttons_when_not_players_turn_or_inactive_game()` — upewnienie się, że ukryte są także `trade-form` i `skip-trade-button`.
- [ ] *(Istniejące testy gościa, `403`, nieaktywnych statusów `Finished`/`Abandoned`/`Waiting`, złej kolejki i gracza z `result` pozostają aktywne i obejmują ten sam endpoint.)*

### `tests/Feature/Game/CreateGameTest.php`
- [ ] Aktualizacja `test_game_screen_renders_player_herd_and_bank_pools()` — dodatkowo sprawdzić obecność `data-test="toggle-bank-button"`, etykiety `Pokaż bank` oraz atrybutów domyślnego ukrycia (`x-show="showBank"` i `x-cloak`) na `bank-panel`.

---

## Niejasności / Pytania przed startem (opcjonalnie)

1. **Sposób ukrywania banku (Alpine.js vs Livewire):** Plan zakłada Alpine.js (`x-data="{ showBank: false }"`, `x-show="showBank"`, `x-cloak`), bo przełączanie jest natychmiastowe bez requestu do serwera i nie usuwa danych z istniejącego testu `CreateGameTest`. *(Rekomendowane: Alpine.js.)*
2. **Wyświetlanie wartości w królikach przy polach formularza:** Czy obok nazw gatunków w formularzu wymiany wyświetlać ich wartość w królikach (np. `Owca (6)`), żeby gracz łatwiej złożył zbilansowaną wymianę? *(Rekomendowane: tak — korzysta bezpośrednio z `Animal::rabbitValue()` bez logiki obliczeniowej w UI.)*

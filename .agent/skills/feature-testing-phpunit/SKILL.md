---
name: feature-testing-phpunit
description: Standard testowania Feature i Unit w PHPUnit 12 na PostgreSQL (flock_and_roll_test) — obowiązkowa checklista edge-case'ów dla akcji gry, asercje widoków Flux UI/data-test oraz weryfikacja composer ci:check.
source_pr: "#4, #6, #11, #12, #13, #14, #30, #32, #33, #34, #35"
---

# Testowanie Feature i Unit (PHPUnit + PostgreSQL)

## Kiedy stosować
- Dopisywanie lub aktualizacja testów w `tests/Feature/` i `tests/Unit/Domain/Game/`.
- Weryfikacja zmian przed commitem i PR.

## Wzorzec (Zalecane)
1. **Konwencja repozytorium (PHPUnit 12):**
   - Repozytorium używa klasowych testów PHPUnit: `extends TestCase`, `use RefreshDatabase;`, metody `public function test_...(): void`.
   - Testy uruchamiaj wyłącznie na PostgreSQL (`flock_and_roll_test`), nigdy na SQLite.
2. **Checklista przypadków brzegowych dla każdej akcji gry:**
   - **Happy path:** poprawna zmiana `status`, `phase`, `turn_count`, `current_seat`, `result`, `state` oraz redirect/flash.
   - **Gość:** niezalogowany użytkownik trafia na `route('login')`, brak zmian w DB.
   - **Autoryzacja:** zalogowany nieuczestnik dostaje `403 Forbidden`, brak zmian w DB.
   - **Wszystkie nieaktywne statusy:** `Waiting`, `Finished`, `Abandoned` (nie nadpisują wyniku gry ani gracza — PR #12, #13).
   - **Stan gracza i tura:** `current_seat !== player->seat` oraz `player->result !== null` (po opuszczeniu lub zakończeniu partii).
   - **Wejście HTTP:** brak/niepoprawna wartość (`422`), nieobsługiwane tryby (`422`), nadmiarowy payload jest ignorowany.
   - **Współbieżność i E2E PvP/AI:** pełny pokój (6. gracz), podwójny start na stale modelu, deterministyczny `DiceRoller`, inwarianty puli `Animal` po atakach Wilka/Lisa i rozmnażaniu, reload w turze bota, brak ruchu bota przy błędzie `roll()` (PR #32, #33, #34).
   - **Regresja reguł wymian:** sprawdzaj dokładny polski komunikat błędu (`'Rozmienienie w dół'`, `'Już opuściłeś tę grę.'`) i brak mutacji `phase`/`state`; weryfikuj, że `QUICK_TRADES` nie zawiera niedozwolonych ofert oraz że wymiany w górę i psy stróżujące nadal działają (PR #30, #35).
3. **Asercje widokowe:**
   - Weryfikuj linki `href` z `<flux:button href="...">`, selektory `data-test="..."` oraz ukrycie przycisków akcji w nieaktywnej grze lub poza swoją turą.
   - Dla kontrolek formularza sprawdzaj wprost atrybuty `disabled` i `checked` (PR #11).
   - Przy złożonej strukturze HTML używaj `DOMXPath` (PR #32).
4. **Brak braków w symetrii statusów:**
   - Jeśli testujesz dostęp do własnych gier i `403` dla obcych, uwzględnij wszystkie 4 statusy z `GameStatus` (`Waiting`, `InProgress`, `Finished`, `Abandoned` — PR #14).
5. **Bramka CI przed commitem:**
   - Uruchom `composer ci:check` (`pint --parallel --test`, `phpstan analyse`, `php artisan test`).

## Czego unikać (Lekcje z Code Review)
- **Pisanie składni Pest (`it('...')`) zamiast PHPUnit:** Repo nie ma zainstalowanego Pesta w `composer.json` — używaj klasowych testów `TestCase`.
- **Pominięcie asercji `disabled`/`checked`:** Samo sprawdzenie obecności `value="ai"` nie dowodzi, że opcja jest zablokowana (PR #11).
- **Wykonywanie review bez zastrzeżenia, gdy PostgreSQL jest wyłączony:** Zawsze jawnie zaznacz, czy testy zostały uruchomione lokalnie (PR #12, #32).
- **Sprawdzanie samego `assertSessionHas('error')`:** Weryfikuj także treść polskiego komunikatu błędu, gdy jest częścią kontraktu (PR #30).

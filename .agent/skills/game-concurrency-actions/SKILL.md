---
name: game-concurrency-actions
description: Standard transakcyjności i współbieżności PostgreSQL (DB::transaction, lockForUpdate, kolejność walidacji, migracje z indeksami FK, bindowanie tras {game:code} i FormRequest). Używaj przy każdej mutacji stanu gry, zasobów jednorazowych lub nowej migracji.
source_pr: "#4, #6, #11, #12, #13"
---

# Transakcyjność, współbieżność i PostgreSQL

## Kiedy stosować
- Każda akcja zmieniająca istniejący rekord `games`, `game_players`, `games.state` (`JSONB`) lub zasób jednorazowy (np. `RegistrationKey`).
- Tworzenie nowych migracji dla PostgreSQL oraz nowych endpointów `POST` w `routes/web.php` i `GameController`.

## Wzorzec (Zalecane)
1. **Blokada pesymistyczna i stała kolejność sprawdzeń w `DB::transaction()`:**
   ```php
   DB::transaction(function () use ($game, $user, $payload): void {
       $lockedGame = $this->lockGame($game->id);          // whereKey($id)->lockForUpdate()->firstOrFail()
       $player = $this->findAuthorizedPlayer($lockedGame, $user); // brak => AuthorizationException (403)
       $this->ensureInProgress($lockedGame);              // zły status => DomainException
       $this->ensurePlayerActive($player);                // result !== null => DomainException
       $this->ensurePlayerTurn($lockedGame, $player);     // current_seat !== seat => DomainException

       $this->phaseResolver->resolve($lockedGame->phase)->handle($lockedGame, $player, $payload);
   });
   ```
2. **Wyjątek dla czystego `INSERT`:**
   - Akcje tworzące nową partię (`CreateGameAction`) nie potrzebują `lockForUpdate()`, ale muszą wykonywać `INSERT` gry i graczy w jednej `DB::transaction()` oraz obsługiwać kolizję unikalnego `code` (`UniqueConstraintViolationException`).
3. **Routing, autoryzacja i walidacja wejścia:**
   - Trasy partii umieszczaj w grupie `middleware(['auth'])` z jawnym bindowaniem `{game:code}`.
   - W kontrolerze waliduj wejście przez dedykowany `FormRequest` (np. `Rule::in([...])` dla `mode`) oraz sprawdzaj `$user instanceof User` (`abort_unless(..., 403)`).
   - Przed zapytaniem po kolumnie `uuid` w PostgreSQL zawsze najpierw zwaliduj format `uuid` (PR #4).
4. **Migracje PostgreSQL:**
   - Dodawaj jawne `->index()` na kolumnach FK (`foreignId()->constrained()` w PostgreSQL nie tworzy indeksu automatycznie — PR #6).
   - Zawsze implementuj kompletną metodę `down()`.

## Czego unikać (Lekcje z Code Review)
- **Sprawdzanie statusu lub tury przed `lockForUpdate()`:** Prowadzi do race condition (np. jednoczesne opuszczenie gry i rzut kośćmi).
- **Przekazywanie surowego `$request->except(['_token'])` do akcji domenowej:** Wprowadzaj walidację/DTO per faza zamiast niekontrolowanej tablicy (plan `006`).
- **Brak transakcji na jednorazowym zasobie:** Zużycie tokena/klucza musi być atomowe z `lockForUpdate()` (PR #4).

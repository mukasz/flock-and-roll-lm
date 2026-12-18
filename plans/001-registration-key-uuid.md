# Plan 001: Ograniczenie rejestracji za pomocą jednorazowego klucza UUID

- **Zadanie Linear:** [SUP-6](https://linear.app/superfarmer-lite-lm/issue/SUP-6/ograniczenie-rejestracji-za-pomoca-jednorazowego-klucza-uuid)
- **Proponowana nazwa brancha:** `sup-6` (lub `feat/registration-key-uuid`)
- **Atomowość PR:** Tak – 4 pliki produkcyjne (migracja, model, akcja Fortify, widok Blade/Flux) + 1 plik testowy. Mieści się w pojedynczym, małym PR.

> **Uwaga architektoniczna (Fortify zamiast Breeze):**
> W opisie `SUP-6` wspomniano kontroler `RegisteredUserController` i widok Laravel Breeze, jednak projekt korzysta z **Laravel Fortify** (`app/Actions/Fortify/CreateNewUser.php`) oraz komponentów **Flux UI** (`resources/views/pages/auth/register.blade.php`). Implementacja powinna objąć te faktyczne punkty wejścia rejestracji.

---

## Cel i zakres

Zabezpieczenie rejestracji nowych kont tak, aby wymagała podania ważnego, nieużytego jednorazowego klucza zaproszenia w formacie UUID z tabeli `registration_keys` w PostgreSQL. Weryfikacja oraz oznaczenie klucza jako zużytego odbywa się atomowo w transakcji bazodanowej z blokadą `lockForUpdate()`.

---

## Lista plików do utworzenia / modyfikacji

1. **`database/migrations/2026_12_17_000001_create_registration_keys_table.php`** *(nowy)*
   - Tabela `registration_keys`:
     - `id`: `$table->id()` (`bigIncrements`, PK)
     - `key`: `$table->uuid('key')->unique()` (not null)
     - `note`: `$table->string('note')->nullable()`
     - `used_by_user_id`: `$table->foreignId('used_by_user_id')->nullable()->constrained('users')->nullOnDelete()`
     - `used_at`: `$table->timestamp('used_at')->nullable()`
     - `timestamps()` (`created_at`, `updated_at`)

2. **`app/Models/RegistrationKey.php`** *(nowy)*
   - Model Eloquent z atrybutem `#[Fillable(['key', 'note', 'used_by_user_id', 'used_at'])]` (spójnie z `App\Models\User`).
   - Docblock `@property` dla PHPStan/Larastan (`$id`, `$key`, `$note`, `$used_by_user_id`, `$used_at`, `$created_at`, `$updated_at`).
   - Metoda `protected function casts(): array` z `'used_at' => 'datetime'`.
   - Relacja `public function usedBy(): BelongsTo` wskazująca na `User::class` po `used_by_user_id`.

3. **`app/Actions/Fortify/CreateNewUser.php`** *(modyfikacja)*
   - Metoda `public function create(array $input): User`:
     - Rozszerzenie `Validator::make($input, [...])` o regułę:
       `'registration_key' => ['required', 'string', 'uuid']`
       *(walidacja formatu UUID przed zapytaniem SQL zapobiega błędowi typu `invalid input syntax for type uuid` w PostgreSQL)*.
     - Przeniesienie weryfikacji klucza i utworzenia użytkownika do `DB::transaction(function () use ($input): User { ... })`:
       - Pobranie klucza z blokadą pesymistyczną: `RegistrationKey::query()->where('key', $input['registration_key'])->lockForUpdate()->first()`.
       - Jeśli `$registrationKey === null` lub `$registrationKey->used_at !== null`: rzucenie `Illuminate\Validation\ValidationException::withMessages(['registration_key' => [__('Podany klucz rejestracji jest nieprawidłowy lub został już wykorzystany.')]])`.
       - Utworzenie użytkownika `User::create([...])`.
       - Aktualizacja rekordu klucza: `used_by_user_id => $user->id`, `used_at => now()`.

4. **`resources/views/pages/auth/register.blade.php`** *(modyfikacja)*
   - Dodanie wymaganego pola `<flux:input>` dla `registration_key` w formularzu `POST {{ route('register.store') }}`:
     - `name="registration_key"`
     - `:label="__('Klucz rejestracji (UUID)')"` (aplikacja w języku polskim)
     - `:value="old('registration_key')"`
     - `type="text"`, `required`, `autocomplete="off"`
     - Komponent `<flux:input>` w Flux automatycznie wyświetla błąd walidacji dla `name="registration_key"`.

5. **`tests/Feature/Auth/RegistrationTest.php`** *(modyfikacja)*
   - Aktualizacja istniejącego testu `test_new_users_can_register` (wymaga teraz utworzenia i przekazania ważnego `RegistrationKey`).
   - Dodanie testów walidacji i zużycia klucza na bazie PostgreSQL `flock_and_roll_test`.

---

## Wpływ na bazę danych i współbieżność

- **Migracja:** Wymagana nowa migracja tworząca tabelę `registration_keys`.
- **Współbieżność:** Sprawdzenie `used_at === null` oraz zapis `used_by_user_id` + `used_at` **muszą** znajdować się wewnątrz jednego `DB::transaction()` z użyciem `lockForUpdate()` na wierszu `registration_keys`. Zapobiega to sytuacji wyścigu (race condition), w której dwa równoległe żądania używają tego samego klucza UUID.
- **`games.state` (`JSONB`):** Brak wpływu – zmiana dotyczy wyłącznie procesu rejestracji konta (`users`, `registration_keys`).

---

## Plan testów (`tests/Feature/Auth/RegistrationTest.php`)

Projekt używa `phpunit/phpunit` z klasą `Tests\TestCase` i `RefreshDatabase` przeciwko bazie PostgreSQL (`flock_and_roll_test` w `phpunit.xml`):

- `test_registration_screen_can_be_rendered`: ekran rejestracji zwraca HTTP 200 i zawiera pole `registration_key`.
- `test_new_users_can_register_with_valid_unused_key` *(happy path)*: rejestracja z istniejącym, nieużytym kluczem UUID kończy się przekierowaniem do `dashboard`, uwierzytelnia użytkownika oraz ustawia `used_by_user_id` i `used_at` na rekordzie `RegistrationKey`.
- `test_registration_fails_without_registration_key`: brak pola `registration_key` zwraca błąd walidacji przy `registration_key` i nie tworzy użytkownika (`Guest`).
- `test_registration_fails_with_invalid_uuid_format`: podanie ciągu niebędącego UUID (np. `'not-a-uuid'`) zwraca błąd walidacji przy `registration_key` bez błędu SQL PostgreSQL.
- `test_registration_fails_with_non_existent_uuid`: podanie poprawnego formatu UUID, którego nie ma w tabeli `registration_keys`, zwraca błąd walidacji przy `registration_key`.
- `test_registration_fails_with_already_used_key`: podanie klucza, który ma ustawione `used_at` (lub ponowna próba użycia tego samego klucza przez drugiego użytkownika), zwraca błąd walidacji przy `registration_key` i nie nadpisuje `used_by_user_id`.
- **Weryfikacja końcowa:** Uruchomienie `composer test` (obejmującego `pint --parallel --test`, `phpstan analyse` oraz `php artisan test`).

---

## Ustalenia produktowe

- **Język interfejsu:** Aplikacja ma być po polsku — etykieta pola w formularzu rejestracji to `Klucz rejestracji (UUID)`, a komunikaty walidacji powinny być po polsku.
- **Usunięcie konta użytkownika:** Zachowanie domyślne — po usunięciu powiązanego użytkownika (`nullOnDelete()` na `used_by_user_id`), pole `used_at` pozostaje ustawione, więc klucz nadal jest traktowany jako zużyty.

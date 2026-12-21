# Plan 014: Karty logowania i rejestracji w stylu GitHub oraz przekierowanie ze strony głównej

- **Zadanie w Linear:** [SUP-12](https://linear.app/superfarmer-lite-lm/issue/SUP-12/m3-02-karty-logowania-i-rejestracji-w-stylu-github-oraz-przekierowanie) (`[M3-02] Karty logowania i rejestracji w stylu GitHub oraz przekierowanie ze strony głównej`)
- **Branch:** `sup-12`
- **Atomowość PR:** Tak — 1 spójny PR (routing + config + usunięcie startowych widoków `welcome`/`dashboard` + layout i widoki autoryzacji + aktualizacja odwołań do `dashboard` + testy Feature).
- **Uwaga dot. zależności:** Zadanie bazuje na okrągłym logo `<x-app-logo-icon />` z PR dla `SUP-26` (obecnie na branchu `sup-26`, commit `cb70401`, jeszcze niezmergowanym do `master`). Przed startem implementacji zmerguj `SUP-26` do `master` lub weź poprawkę na `tests/Feature/BrandingTest.php` oraz wygląd `app-logo-icon.blade.php`.

## Cel i zakres

Zastąpienie startowych stron Laravela (`welcome`, `dashboard`) pojedynczym przekierowaniem `302` ze strony głównej `/` (zalogowany → `/lobby`, gość → `/login`) oraz przebudowa layoutu autoryzacji na wyśrodkowaną kartę w stylu GitHuba z okrągłym logo i tytułem nad kartą oraz drugą, mniejszą kartą przełączającą między logowaniem a rejestracją pod formularzem — przy zachowaniu domyślnej kolorystyki Laravel / Flux UI (`zinc` + `primary`) i pełnej obsługi jednorazowych kluczy UUID z `registration_keys`.

## Lista plików do utworzenia / modyfikacji

### Routing, konfiguracja i usunięcie nieużywanych widoków
1. **`routes/web.php`** *(modyfikacja)*
   - Zastąpienie `Route::view('/', 'welcome')->name('home');` pojedynczym redirectem `302` z zachowaniem nazwy `home`:
     ```php
     Route::get('/', fn () => auth()->check()
         ? redirect()->route('lobby')
         : redirect()->route('login')
     )->name('home');
     ```
   - Usunięcie grupy z `Route::view('dashboard', 'dashboard')->name('dashboard');`.
2. **`config/fortify.php`** *(modyfikacja)*
   - Zmiana `'home' => '/dashboard'` na `'home' => '/lobby'`.
3. **`resources/views/welcome.blade.php`** *(usunięcie)*
4. **`resources/views/dashboard.blade.php`** *(usunięcie)*

### Aktualizacja istniejących odwołań do usuniętej trasy `dashboard`
*(Aby usunięcie `route('dashboard')` nie wywoływało `RouteNotFoundException` ani martwych przekierowań.)*
5. **`resources/views/components/passkey-verify.blade.php`** *(modyfikacja)*
   - Linia 36: zmiana fallbacku `response.redirect || '/dashboard'` na `response.redirect || '/lobby'`.
6. **`resources/views/pages/settings/⚡profile.blade.php`** *(modyfikacja)*
   - Linia 63: zmiana `route('dashboard', absolute: false)` na `route('lobby', absolute: false)`.
7. **`resources/views/layouts/app/sidebar.blade.php`** *(modyfikacja)*
   - Linia 9: logo `<x-app-logo ... href="{{ route('lobby') }}" wire:navigate />`.
   - Linie 15–17: usunięcie zduplikowanego elementu `Dashboard` (pozostaje `Lobby`).
8. **`resources/views/layouts/app/header.blade.php`** *(modyfikacja)*
   - Linie 10, 13, 50, 56: podmiana `route('dashboard')` / `request()->routeIs('dashboard')` na `route('lobby')` / `request()->routeIs('lobby')` oraz etykiety `Dashboard` na `Lobby`.

### Layout i widoki autoryzacji w stylu GitHuba
9. **`resources/views/layouts/auth.blade.php`** *(modyfikacja)*
   - Zmiana z `<x-layouts::auth.simple>` na `<x-layouts::auth.card>` z przekazaniem `:title="$title ?? null"` oraz opcjonalnego slotu `<x-slot:footer>` (gdy `@isset($footer)`).
10. **`resources/views/layouts/auth/card.blade.php`** *(modyfikacja)*
    - Układ: `min-h-dvh`, wyśrodkowanie w pionie i poziomie (`flex min-h-dvh flex-col items-center justify-center gap-4 px-4 py-8`), neutralna paleta Laravel / Flux UI (`bg-zinc-50 dark:bg-zinc-950`).
    - Kolumna formularza: `flex w-full max-w-[360px] flex-col gap-4` (komfortowe dopasowanie na ekranach mobile ~360–412 px).
    - Nagłówek nad kartą: link do `route('home')` z okrągłym logo `<x-app-logo-icon class="size-12" />` oraz tytułem (np. `Flock & Roll` / `$heading ?? 'Flock & Roll'`).
    - Główna karta: `rounded-xl border border-zinc-200 bg-white px-6 py-6 text-zinc-900 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-100` (mniejszy padding niż dotychczasowe `px-10 py-8`, by nie ściskać pól w `max-w-[360px]`).
    - Opcjonalna druga karta pod główną (`@isset($footer)`): `rounded-xl border border-zinc-200 bg-white px-6 py-4 text-center text-sm text-zinc-600 shadow-xs dark:border-zinc-800 dark:bg-zinc-900 dark:text-zinc-400`.
11. **`resources/views/pages/auth/login.blade.php`** *(modyfikacja)*
    - Zachowanie formularza `POST` do `route('login.store')`, passkey verify, pola `email`, `password` (z linkiem *„Zapomniałeś hasła?”*), checkboxa `remember` (*„Zapamiętaj mnie”*) i przycisku `variant="primary"` (*„Zaloguj się”*, `data-test="login-button"`).
    - Przeniesienie linku przełączającego na rejestrację z wnętrza karty do `<x-slot:footer>`: *„Nie masz jeszcze konta?”* + `<flux:link :href="route('register')" wire:navigate>Zarejestruj się</flux:link>` (z `data-test="register-link"`).
    - Pełne polskie etykiety, nagłówek (`<x-auth-header>`) i komunikaty w całym widoku (zgodnie z decyzją produktową — patrz sekcja poniżej).
12. **`resources/views/pages/auth/register.blade.php`** *(modyfikacja)*
    - Zachowanie wszystkich pól (`name`, `email`, `password`, `password_confirmation`, `registration_key` z etykietą *„Klucz rejestracji (UUID)”*) i przycisku `data-test="register-user-button"` (*„Utwórz konto”*) bez zmian w `CreateNewUser.php`.
    - Przeniesienie linku przełączającego na logowanie do `<x-slot:footer>`: *„Masz już konto?”* + `<flux:link :href="route('login')" wire:navigate>Zaloguj się</flux:link>`.
    - Pełne polskie etykiety, nagłówek i placeholdery w całym widoku.
13. **Pozostałe widoki w `resources/views/pages/auth/`** *(modyfikacja — spójność układu i pełne tłumaczenie na język polski)*
    - `forgot-password.blade.php` — przeniesienie linku powrotu do logowania (*„Wróć do logowania”*) do `<x-slot:footer>`, polskie teksty, spójne `gap-4`/`gap-5`.
    - `reset-password.blade.php` — polskie teksty, spójne odstępy w `max-w-[360px]`.
    - `confirm-password.blade.php` — polskie teksty (również etykiety przekazywane do `<x-passkey-verify>`), spójne odstępy w `max-w-[360px]`.
    - `verify-email.blade.php` — polskie teksty, usunięcie zbędnego `mt-4`, pełna szerokość formularza przycisku wyślij ponownie.
    - `two-factor-challenge.blade.php` — polskie teksty, weryfikacja szerokości `<flux:otp length="6" />` wewnątrz `max-w-[360px]` (na mobile 360 px minus `px-6` = 312 px szerokości roboczej), spójne `dark:text-zinc-400`.
    - `resources/views/components/passkey-verify.blade.php` — jeśli zawiera domyślne angielskie etykiety, przetłumaczenie ich na język polski (obok zmiany fallbacku `'/dashboard'` → `'/lobby'`).

### Testy (`tests/Feature/`)
14. **`tests/Feature/ExampleTest.php`** *(modyfikacja)*
    - Sprawdzenie, że gość na `GET /` (`route('home')`) otrzymuje pojedynczy redirect `302` na `route('login')`.
    - Sprawdzenie, że zalogowany użytkownik na `GET /` (`route('home')`) otrzymuje pojedynczy redirect `302` na `route('lobby')`.
15. **`tests/Feature/DashboardTest.php`** *(modyfikacja lub usunięcie + zastąpienie w `ExampleTest.php`)*
    - Aktualizacja tak, aby nie odwoływał się do usuniętego `route('dashboard')` — weryfikacja niedostępności `/dashboard` (`404`) oraz przekierowań z `/` (gość → `/login`, zalogowany → `/lobby`).
16. **`tests/Feature/Auth/AuthenticationTest.php`** *(modyfikacja)*
    - Linia 32: zmiana `assertRedirect(route('dashboard', absolute: false))` na `assertRedirect(route('lobby', absolute: false))`.
    - Dodatkowe asercje renderu karty na `/login` (obecność `data-test="login-button"`, linku do `route('register')`, okrągłego logo `flock-and-roll-logo.png` lub `<img` w nagłówku karty).
17. **`tests/Feature/Auth/RegistrationTest.php`** *(modyfikacja)*
    - Linia 48: zmiana `assertRedirect(route('dashboard', absolute: false))` na `assertRedirect(route('lobby', absolute: false))`.
    - Weryfikacja linku do `route('login')` na `/register`.
18. **`tests/Feature/Auth/EmailVerificationTest.php`** *(modyfikacja)*
    - Linie 59 i 92: zmiana `assertRedirect(route('dashboard', absolute: false).'?verified=1')` na `assertRedirect(route('lobby', absolute: false).'?verified=1')`.
19. **`tests/Feature/BrandingTest.php`** *(warunkowo, jeśli `SUP-26` jest zmergowany)*
    - Linia 84: usunięcie `'/dashboard'` z pętli `foreach (['/dashboard', '/lobby'] as $uri)`.

## Wpływ na bazę danych i współbieżność

- **Migracje:** Brak.
- **Współbieżność / `DB::transaction()` / `lockForUpdate()`:** Brak zmian — logika rejestracji i konsumpcji jednorazowego klucza w `CreateNewUser.php` pozostaje bez zmian.
- **Struktura `games.state` (`JSONB`):** Bez zmian.

## Plan testów w PHPUnit (Checklist)

Wszystkie testy klasowe (`extends TestCase`, `use RefreshDatabase;`, metody `test_...()`), uruchamiane na PostgreSQL (`flock_and_roll_test`):

- `ExampleTest`:
  - `test_guest_visiting_home_is_redirected_to_login()` — `GET /` zwraca `302` z lokalizacją `route('login')`.
  - `test_authenticated_user_visiting_home_is_redirected_to_lobby()` — `GET /` jako zalogowany zwraca `302` z lokalizacją `route('lobby')`.
- `DashboardTest`:
  - `test_dashboard_route_no_longer_exists()` — `GET /dashboard` (jako gość i jako zalogowany) zwraca `404`.
  - *(lub przeniesienie obu testów redirectów `/` do `ExampleTest` i pozostawienie `DashboardTest` do usunięcia — patrz pytania).*
- `Auth/AuthenticationTest`:
  - `test_login_screen_can_be_rendered()` — `200 OK`, zawiera `data-test="login-button"`, link `href="{{ route('register') }}"` oraz sekcję z kartą (`max-w-[360px]`, `min-h-dvh`).
  - `test_users_can_authenticate_using_the_login_screen()` — przekierowanie na `route('lobby', absolute: false)`.
  - `test_users_can_not_authenticate_with_invalid_password()` — błąd walidacji w `email`, nadal gość.
  - `test_users_with_two_factor_enabled_are_redirected_to_two_factor_challenge()` — bez regresji.
  - `test_users_can_logout()` — redirect na `route('home')`, wylogowanie.
- `Auth/RegistrationTest`:
  - `test_registration_screen_can_be_rendered()` — `200 OK`, zawiera `name="registration_key"`, `Klucz rejestracji (UUID)` oraz link `href="{{ route('login') }}"`.
  - `test_new_users_can_register_with_valid_unused_key()` — przekierowanie na `route('lobby', absolute: false)` i oznaczenie klucza jako zużytego.
  - Pozostałe testy negatywne (brak klucza, zły UUID, nieistniejący UUID, zużyty klucz) — bez regresji.
- `Auth/EmailVerificationTest`:
  - Przekierowania po weryfikacji na `route('lobby', absolute: false).'?verified=1'`.
- `Auth/PasswordResetTest`, `Auth/PasswordConfirmationTest`, `Auth/TwoFactorChallengeTest`:
  - Wszystkie przechodzą po zmianie layoutu `auth.blade.php` na `auth.card`.
- Weryfikacja końcowa: `composer ci:check` (`pint --parallel --test`, `phpstan analyse`, `php artisan test`).

## Decyzje produktowe / Pytania przed startem

- **Język tekstów na kartach auth (rozstrzygnięte):** Wszystkie widoki autoryzacji (`resources/views/pages/auth/*` oraz etykiety w `passkey-verify.blade.php`) tłumaczymy na język polski (m.in. *„Nie masz jeszcze konta? Zarejestruj się”*, *„Masz już konto? Zaloguj się”*).
- **Kolejność z `SUP-26` (do potwierdzenia):** Branch `sup-26` (okrągłe logo) jest już zaimplementowany lokalnie, ale jeszcze nie w `master`. Rekomendacja: utworzyć `sup-12` po zmergowaniu `sup-26` do `master`, aby uniknąć konfliktu w `BrandingTest.php` i mieć od razu docelowe okrągłe logo nad kartą.

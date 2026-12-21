# Plan 014: Usunięcie panelu bocznego (sidebar) i linków startowych na rzecz uproszczonego górnego paska

- **Zadanie Linear:** [SUP-27](https://linear.app/superfarmer-lite-lm/issue/SUP-27/m3-03-usuniecie-panelu-bocznego-sidebar-i-linkow-startowych-na-rzecz) (`[M3-03] Usunięcie panelu bocznego (sidebar) i linków startowych na rzecz uproszczonego górnego paska`)
- **Branch:** `sup-27`
- **Atomowość PR:** Tak — 1 mały, czytelny PR (2 zmodyfikowane layouty Blade, 2 usunięte nieużywane ikony Flux, opcjonalne usunięcie `sidebar.blade.php` + testy w `tests/Feature/`).

## Cel i zakres

Zastąpienie panelu bocznego (`layouts.app.sidebar`) oraz domyślnych linków Laravel Starter Kita (`Repository`, `Documentation`, `Search`, `Dashboard`) uproszczonym górnym paskiem nawigacyjnym (`layouts.app.header`) z okrągłym logo **Flock & Roll** po lewej (link do `/lobby`) oraz kompaktowym menu konta użytkownika po prawej (inicjały/awatar bez pełnej nazwy na przycisku, żeby pasek mieścił się w jednej linii na ekranach 360–412 px).

## Lista plików do utworzenia / modyfikacji / usunięcia

1. **`resources/views/layouts/app.blade.php`** (modyfikacja)
   - Zmiana z `<x-layouts::app.sidebar :title="$title ?? null">` na `<x-layouts::app.header :title="$title ?? null">`.
   - Dodanie atrybutu `container` na `<flux:main container>`, aby treść widoków (`/lobby`, `/games/{code}`, `/settings/*`) była spójnie wyśrodkowana i wyrównana do `<flux:header container>`.

2. **`resources/views/layouts/app/header.blade.php`** (modyfikacja)
   - Pozostawienie prostego `<flux:header container class="border-b border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">`:
     - **Lewa strona:** `<x-app-logo href="{{ route('lobby') }}" wire:navigate class="shrink-0" />` (renderuje okrągłe `<x-app-logo-icon />` + nazwę **Flock & Roll**, linkujące do `route('lobby')`).
     - `<flux:spacer />`
     - **Prawa strona:** `<flux:dropdown position="bottom" align="end">` z kompaktowym triggerem `<flux:profile :initials="auth()->user()->initials()" icon-trailing="chevron-down" data-test="user-menu-button" />` (bez pełnej nazwy użytkownika obok awatara — nie ściska paska na mobile ~360–412 px).
       - Wewnątrz `<flux:menu>`:
         - Nagłówek z `<flux:avatar :name="auth()->user()->name" :initials="auth()->user()->initials()" />`, nazwą (`auth()->user()->name`) i e-mailem (`auth()->user()->email`) z klasą `truncate`.
         - `<flux:menu.separator />`
         - `<flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate data-test="settings-menu-item">Ustawienia</flux:menu.item>`
         - `<flux:menu.separator />`
         - Formularz `<form method="POST" action="{{ route('logout') }}" class="w-full">` z `@csrf` i przyciskiem `<flux:menu.item as="button" type="submit" icon="arrow-right-start-on-rectangle" class="w-full cursor-pointer" data-test="logout-button">Wyloguj się</flux:menu.item>`.
   - Usunięcie:
     - przycisku hamburgera `<flux:sidebar.toggle>` i całego bloku `<!-- Mobile Menu --> <flux:sidebar collapsible="mobile" ...>`,
     - linku `Dashboard` i przycisku `Search`,
     - linków `Repository` (`https://github.com/laravel/livewire-starter-kit`) oraz `Documentation` (`https://laravel.com/docs/starter-kits#livewire`).
   - Zachowanie `@persist('toast')` z `<flux:toast.group><flux:toast /></flux:toast.group>` oraz `@fluxScripts`.
   - Uwaga dot. polskich etykiet: w repo nie ma katalogu `lang/` (`APP_LOCALE=en`), więc `{{ __('Settings') }}` i `{{ __('Log out') }}` renderowałyby się po angielsku — w `header.blade.php` użyć spójnie `Ustawienia` i `Wyloguj się` zgodnie z treścią zadania SUP-27 i skillem `livewire-flux-thin-ui`.

3. **Porządki w plikach nieużywanych** (usunięcie)
   - `resources/views/flux/icon/folder-git-2.blade.php` — zweryfikowano `git grep`: używany wyłącznie w usuwanych linkach `Repository` w `header.blade.php` i `sidebar.blade.php`.
   - `resources/views/flux/icon/book-open-text.blade.php` — zweryfikowano `git grep`: używany wyłącznie w usuwanych linkach `Documentation` w `header.blade.php` i `sidebar.blade.php`.
   - `resources/views/layouts/app/sidebar.blade.php` — zweryfikowano `git grep`: po zmianie w `app.blade.php` nic nie odwołuje się do `layouts::app.sidebar` ani `layouts.app.sidebar`.
   - **Nie usuwać** propa `:sidebar` z `resources/views/components/app-logo.blade.php`, ponieważ jest testowany w `tests/Feature/BrandingTest.php` (`test_app_logo_renders_icon_and_flock_and_roll_name`).

4. **Weryfikacja szerokości widoków (bez zmian, jeśli wystarczające)**
   - `resources/views/pages/⚡lobby.blade.php` (linia 41) posiada już `<section class="mx-auto flex w-full max-w-5xl flex-col gap-6">`.
   - `resources/views/pages/games/⚡show.blade.php` (linia 134) posiada już `<section class="mx-auto flex w-full max-w-5xl flex-col gap-6">`.
   - Po zmianie na `<flux:main container>` w `app.blade.php` zweryfikować wizualnie/responsownie `/lobby`, `/games/{code}` i `/settings/profile` (szczególnie 360–412 px).

5. **`tests/Feature/LobbyTest.php`** (modyfikacja)
   - Dopisanie testów weryfikujących nowy nagłówek i brak sidebara (szczegóły poniżej).

> [!NOTE]
> Poza zakresem SUP-27 (nie ruszać w tym PR): w `resources/views/pages/games/⚡show.blade.php` występuje zduplikowany blok `victory-modal` (linie 160–209 oraz 422–471). Warto założyć osobne zadanie porządkowe, jeśli nie było jeszcze zgłoszone.

## Wpływ na bazę danych i współbieżność

- **Migracje:** Brak (zmiana czysto prezentacyjna w Blade).
- **`DB::transaction()` / `lockForUpdate()`:** Nie dotyczy (brak mutacji stanu gry i bazy danych).
- **`games.state` (`JSONB`):** Brak zmian.

## Plan testów w PHPUnit (Checklist)

Nowe testy w `tests/Feature/LobbyTest.php`:
- `test_authenticated_pages_render_simplified_header_without_sidebar_or_starter_links()`:
  - Dla zalogowanego użytkownika sprawdzić odpowiedzi z `route('lobby')`, `route('games.show', $game)` (uczestnik) oraz `route('profile.edit')`:
    - `assertOk()`
    - `assertSee('Flock &amp; Roll', false)`
    - `assertSee('href="'.route('lobby').'"', false)`
    - `assertSee('data-test="user-menu-button"', false)`
    - `assertSee('href="'.route('profile.edit').'"', false)`
    - `assertSee('action="'.route('logout').'"', false)`
    - `assertSee('data-test="logout-button"', false)`
    - `assertSee('Ustawienia')` i `assertSee('Wyloguj się')`
    - `assertSee($user->name)` i `assertSee($user->email)`
    - `assertDontSee('data-flux-sidebar', false)`
    - `assertDontSee('https://github.com/laravel/livewire-starter-kit', false)`
    - `assertDontSee('https://laravel.com/docs/starter-kits#livewire', false)`
    - `assertDontSee('Repository')`
    - `assertDontSee('Documentation')`
- `test_removed_starter_icons_do_not_exist()` (opcjonalny lub pominięty — wystarczające testy renderowania powyżej).

Weryfikacja istniejących testów i bramki CI:
- `php artisan test tests/Feature/LobbyTest.php tests/Feature/Settings tests/Feature/BrandingTest.php tests/Feature/DashboardTest.php`
- `composer ci:check` (`pint --parallel --test`, `phpstan analyse`, `php artisan test`)
- Manualna/wizualna kontrola szerokości górnego paska na viewportach ~360–412 px (jedna linia, brak poziomego scrolla).

## Niejasności / Pytania przed startem

1. Czy `resources/views/layouts/app/sidebar.blade.php` oraz nieużywany po jego usunięciu `resources/views/components/desktop-user-menu.blade.php` również usunąć w tym PR, czy na razie zostawić? (Plan zakłada usunięcie `sidebar.blade.php` i ikon `folder-git-2`, `book-open-text`.)
2. Czy w menu użytkownika zostawić polskie etykiety **Ustawienia** / **Wyloguj się** (zgodnie z SUP-27), czy trzymać angielskie `{{ __('Settings') }}` / `{{ __('Log out') }}` jak dotychczas w starterze? (Plan zakłada polskie etykiety.)

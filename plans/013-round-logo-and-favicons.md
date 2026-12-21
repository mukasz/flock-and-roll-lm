# Plan 013: Wdrożenie nowego okrągłego logo Flock & Roll (`app-logo`, `favicon`)

- **Zadanie w Linear:** [SUP-26](https://linear.app/superfarmer-lite-lm/issue/SUP-26/m3-01-wdrozenie-nowego-okraglego-logo-flock-and-roll-app-logo-favicon) (`[M3-01] Wdrożenie nowego okrągłego logo Flock & Roll (app-logo, favicon)`)
- **Branch:** `sup-26`
- **Atomowość PR:** Tak — 1 mały, spójny PR (zasoby statyczne w `public/`, 2 komponenty Blade + ewentualna korekta fallbacku nazwy, 1 test Feature).

## Cel i zakres

Zastąpienie domyślnych ikon z Laravel starter kita nowym, okrągłym logo **Flock & Roll** oraz powiązanymi faviconami (`favicon.svg`, `favicon.ico`, `apple-touch-icon.png`). Logo ma być spójnie wyświetlane w nagłówku, sidebarze, widokach autoryzacji i zakładce przeglądarki, zachowując czytelność w trybie jasnym i ciemnym (desktop i mobile).

## Lista plików do utworzenia / modyfikacji

### Zasoby statyczne (`public/`)
Przed pobraniem plików należy ponownie wywołać `get_issue` w MCP Linear dla `SUP-26`, aby uzyskać świeże podpisane URL-e do załączników:
- `flock-and-roll-favicon-16x16.svg` (16×16)
- `flock-and-roll-logo(2).png` (1024×1024)

Pliki do aktualizacji / dodania:
1. **`public/favicon.svg`** *(modyfikacja)*
   - Zapisanie dostarczonego i zoptymalizowanego pliku `flock-and-roll-favicon-16x16.svg`.
2. **`public/favicon.ico`** *(modyfikacja)*
   - Wygenerowanie wielorozmiarowego pliku `.ico` (np. 16×16, 32×32, 48×48) z `flock-and-roll-logo(2).png`.
3. **`public/apple-touch-icon.png`** *(modyfikacja)*
   - Wygenerowanie i zoptymalizowanie ikony `180×180` PNG z `flock-and-roll-logo(2).png`.
4. **`public/images/flock-and-roll-logo.png`** *(nowy plik)*
   - Zoptymalizowana wersja rastrowa `flock-and-roll-logo(2).png` przeskalowana do np. `256×256` (ostra w Retina dla rozmiarów UI `32–40px`, bez wysyłania surowego pliku `1024×1024`).

### Komponenty i widoki (`resources/views/`)
5. **`resources/views/components/app-logo-icon.blade.php`** *(modyfikacja)*
   - Zastąpienie domyślnego `<svg>` kostki Laravela elementem `<img>`:
     ```blade
     <img
         src="{{ asset('images/flock-and-roll-logo.png') }}"
         alt="Flock & Roll"
         {{ $attributes->merge(['class' => 'rounded-full object-cover']) }}
     />
     ```
   - Dzięki `merge(['class' => 'rounded-full object-cover'])` klasy przekazywane przez istniejące layouty (`size-5`, `size-9`, `me-2 h-7`) pozostaną respektowane, a ikona zawsze będzie okrągła.
6. **`resources/views/components/app-logo.blade.php`** *(modyfikacja)*
   - Aktualizacja obu wariantów (`@if($sidebar)` oraz `@else`):
     - Zmiana nazwy marki na `Flock & Roll` (np. `:name="config('app.name') === 'Laravel' ? 'Flock & Roll' : config('app.name', 'Flock & Roll')"` lub bezpośrednio `:name="'Flock & Roll'"` — patrz sekcja *Niejasności*).
     - Zmiana kontenera slotu `logo`: usunięcie `rounded-md bg-accent-content text-accent-foreground` na rzecz `rounded-full overflow-hidden` (aby pełne, okrągłe logo PNG nie miało kwadratowego tła w trybie jasnym ani ciemnym).
     - Powiększenie ikony w slocie z `size-5` na `size-8` (`<x-app-logo-icon class="size-8" />`), aby wypełniała okrągły kontener `size-8`.
7. **`resources/views/partials/head.blade.php`** *(weryfikacja — bez wymaganych zmian)*
   - Już zawiera poprawne odwołania do `/favicon.ico`, `/favicon.svg` i `/apple-touch-icon.png` (linie 8–10). Ewentualnie do sprawdzenia spójność `<link>` z `resources/views/welcome.blade.php` (linie 9–11).
8. **`resources/views/layouts/auth/split.blade.php`** *(opcjonalna drobna korekta)*
   - Linia 12 używa `class="me-2 h-7 fill-current text-white"` wewnątrz `span.h-10.w-10` — jeśli po renderze `<img>` będzie spłaszczone lub przesunięte, zmienić na `size-8`. (`simple.blade.php` i `card.blade.php` już używają kwadratowego `size-9`.)

### Testy (`tests/Feature/`)
9. **`tests/Feature/BrandingTest.php`** *(nowy plik — PHPUnit 12)*

## Wpływ na bazę danych i współbieżność

- **Migracje:** Brak (zadanie czysto frontendowe / zasoby statyczne).
- **Współbieżność / `DB::transaction()` / `lockForUpdate()`:** Nie dotyczy.
- **Struktura `games.state` (`JSONB`):** Bez zmian.

## Plan testów w PHPUnit (Checklist)

Plik `tests/Feature/BrandingTest.php` (`extends TestCase`, `use RefreshDatabase;`):

- [ ] `test_brand_assets_exist_and_are_non_empty()` — weryfikuje istnienie i niezerowy rozmiar plików `public/favicon.svg`, `public/favicon.ico`, `public/apple-touch-icon.png` oraz `public/images/flock-and-roll-logo.png`.
- [ ] `test_favicon_svg_replaces_default_laravel_icon()` — weryfikuje, że `public/favicon.svg` zawiera znacznik `<svg` i nie zawiera domyślnej ścieżki starter kita Laravel (`M17.2 5.633`).
- [ ] `test_app_logo_icon_renders_round_flock_and_roll_image()` — renderuje komponent `<x-app-logo-icon class="size-9" />` (`Blade::render(...)`) i sprawdza obecność `images/flock-and-roll-logo.png`, `rounded-full`, `size-9`, `alt="Flock & Roll"` oraz brak domyślnego SVG (`<path`, `M17.2 5.633`).
- [ ] `test_app_logo_renders_icon_and_flock_and_roll_name()` — renderuje `<x-app-logo />` oraz `<x-app-logo :sidebar="true" />` i sprawdza obecność `images/flock-and-roll-logo.png`, `rounded-full` oraz tekstu `Flock & Roll`.
- [ ] `test_public_and_auth_pages_include_favicon_links_and_logo()` — żądania `GET /` i `GET /login` zwracają `200`, zawierają linki `/favicon.ico`, `/favicon.svg`, `/apple-touch-icon.png`, a `/login` renderuje `images/flock-and-roll-logo.png`.
- [ ] `test_authenticated_layout_renders_flock_and_roll_logo()` — zalogowany użytkownik na `GET /dashboard` oraz `GET /lobby` otrzymuje `200`, linki faviconów, `images/flock-and-roll-logo.png` oraz tekst `Flock & Roll`.
- [ ] Weryfikacja bramki CI: `composer ci:check`.

## Niejasności / Pytania przed startem (opcjonalnie)

1. **Nazwa aplikacji (`APP_NAME` vs stały napis w `app-logo.blade.php`):** W repozytorium `config/app.php` i `.env.example` mają domyślne `APP_NAME=Laravel`. Czy zmieniamy również domyślną nazwę w `app-logo.blade.php` na `'Flock & Roll'` (lub aktualizujemy fallback w `config/app.php` na `'Flock & Roll'`), aby w nagłówku i tytule zawsze pojawiała się nazwa **Flock & Roll** zamiast `Laravel`?
2. **Wygląd w `resources/views/layouts/auth/`:** Czy logo w kartach logowania (`simple`, `card`, `split`) ma być wyświetlane jako czysty obrazek bez dodatkowego tła (tak jak w `app-logo`), bez konieczności przygotowywania osobnego wariantu dark/light?

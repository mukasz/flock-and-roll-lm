# Plan 001: Naprawa CI na GitHub Actions – ujednolicenie wersji PHP (8.4)

- **Powiązane zadanie Linear:** [SUP-7](https://linear.app/superfarmer-lite-lm/issue/SUP-7/naprawa-ci-na-github-actions-niezgodnosc-wersji-php-83-vs-841-w)
- **Proponowana nazwa brancha:** `fix/sup-7-ci-php-version` (lub `sup-7`)

## Cel i zakres

Celem tego PR jest usunięcie błędu kroku `composer setup` (exit code 2) w pipeline GitHub Actions wynikającego z niezgodności wersji PHP w środowisku CI (`8.3.38`) z zablokowanymi zależnościami w `composer.lock` (`symfony/* v8.2.x` wymagającymi `PHP >= 8.4.1`). W ramach zadania ujednolicamy środowisko CI oraz wymagania `composer.json` do PHP `8.4` (Opcja A z SUP-7, zalecana).

## Lista plików do utworzenia / modyfikacji

1. `.github/workflows/tests.yml` (modyfikacja)
   - W kroku `Setup PHP` (`shivammathur/setup-php`) zmienić `php-version: '8.3'` na `php-version: '8.4'`.
2. `composer.json` (modyfikacja)
   - W sekcji `"require"` zmienić `"php": "^8.3"` na `"php": "^8.4"`, aby wymaganie w `composer.json` było spójne z pakietami zablokowanymi w `composer.lock` (`>=8.4.1`) oraz ze środowiskiem CI.
   - *(Brak zmian w `composer.lock`, ponieważ obecny lockfile jest już poprawnie wygenerowany dla PHP `>=8.4.1`.)*

## Wpływ na bazę danych i współbieżność

- **Migracje:** Brak (zadanie dotyczy wyłącznie konfiguracji CI oraz metadanych zależności PHP).
- **Transakcje i `games.state` (`JSONB`):** Brak wpływu na logikę gry, `DB::transaction()`, `lockForUpdate()` ani strukturę `games.state`.

## Plan weryfikacji i testów (Pest / CI)

Zmiana nie wprowadza nowego kodu domenowego w `app/`, dlatego nie wymaga dopisywania nowych przypadków `it('...')` w `tests/`. Weryfikacja polega na uruchomieniu pełnego łańcucha walidacji lokalnie i w GitHub Actions:

- [ ] `composer validate --strict` – potwierdzenie poprawności i spójności `composer.json` z `composer.lock`.
- [ ] `composer install` (w ramach `composer setup`) na PHP 8.4 – zakończenie z exit code `0`, bez błędów niezgodności wersji platformy.
- [ ] `composer ci:check` – pomyślne przejście wszystkich etapów:
  - `@php artisan config:clear --ansi`
  - `@lint:check` (`pint --parallel --test`)
  - `@types:check` (`phpstan analyse`)
  - `@php artisan test` (istniejący zestaw testów Pest przechodzi na zielono).
- [ ] Pipeline `.github/workflows/tests.yml` na GitHub Actions po pushu – wszystkie checki zielone.

## Niejasności / Pytania przed startem

1. Plan zakłada **Opcję A** (podniesienie CI i `composer.json` do PHP `8.4`, zgodnie z zaleceniem w `SUP-7` i obecnym `composer.lock` zawierającym Symfony `8.2.x` / Laravel `13.47.0`). Jeśli docelowe środowisko produkcyjne/hostingowe wymusza pozostanie przy PHP `8.3`, należy zamiast tego zrealizować **Opcję B** (`"config": { "platform": { "php": "8.3" } }` w `composer.json` + `composer update` w celu cofnięcia `symfony/*` do `^7.4`).

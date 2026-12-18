# Flock & Roll (`flock-and-roll`)

Przeglądarkowa adaptacja gry planszowej **Flock & Roll** zbudowana w oparciu o **Laravel**, **Livewire (Single-File Components)**, **Flux UI** oraz **PostgreSQL**.

## Status projektu

- **M1 (Fundamenty, autoryzacja z kluczem rejestracji, modele lobby, Docker + Render + Neon):** na ukończeniu
- **M2 (Silnik domenowy gry `app/Domain/Game/`, rozgrywka Solo / AI / PvP):** start prac

## Tryby rozgrywki

- **Solo** – gra jednoosobowa przeciwko bankowi (MVP).
- **vs AI** – rozgrywka z botem sterowanym regułami heurystycznymi.
- **1v1 (PvP)** – rozgrywka wieloosobowa w pokojach z kodem zaproszenia.

---

## Stack technologiczny i infrastruktura

- **Backend:** PHP 8.3+ (zalecane 8.4+), Laravel 11+ (aktualnie Laravel 13), Laravel Fortify
- **Frontend:** Blade, Tailwind CSS, Flux UI, Livewire (Single-File Components)
- **Baza danych:** PostgreSQL 16 (lokalnie przez Docker Compose; produkcyjnie [Neon.tech](https://neon.tech) Serverless PostgreSQL; stan partii przechowywany w kolumnie `games.state` jako `JSONB`)
- **Hosting / CI:** [Render.com](https://render.com) (kontener Docker definiowany przez `Dockerfile` i `render.yaml`, auto-deploy z gałęzi `master`)
- **Testy:** Pest (`php artisan test`) uruchamiany wyłącznie na PostgreSQL (`flock_and_roll_test`, bez SQLite)

---

## Uruchomienie lokalne (Quick Start)

### Wymagania

- PHP 8.3+ (zalecane 8.4+) z rozszerzeniami `pdo_pgsql` i `pgsql`
- Composer
- Node.js + npm
- Docker oraz Docker Compose (lub lokalnie działający PostgreSQL 16)

### 1. Klonowanie i instalacja zależności

```bash
git clone https://github.com/mukasz/flock-and-roll-lm.git
cd flock-and-roll-lm
composer install
npm install && npm run build
```

### 2. Baza danych PostgreSQL (Docker Compose)

Uruchom kontener z PostgreSQL 16:

```bash
docker compose up -d
```

Domyślne dane z `docker-compose.yml` tworzą bazę `flock_and_roll` (użytkownik `flock_and_roll`, hasło `secret`, port `5432`).
Aby uruchamiać testy Pest, utwórz również dedykowaną bazę testową `flock_and_roll_test`:

```bash
docker exec -it flock-and-roll-db psql -U flock_and_roll -d flock_and_roll -c "CREATE DATABASE flock_and_roll_test;"
```

### 3. Konfiguracja `.env` i migracje

Skopiuj plik środowiskowy i wygeneruj klucz aplikacji:

```bash
cp .env.example .env
php artisan key:generate
```

W pliku `.env` skonfiguruj połączenie z PostgreSQL:

```env
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=flock_and_roll
DB_USERNAME=flock_and_roll
DB_PASSWORD=secret
```

Następnie uruchom migracje:

```bash
php artisan migrate
```

### 4. Rejestracja konta (klucz `registration_keys`)

Rejestracja nowego użytkownika w aplikacji wymaga podania jednorazowego klucza UUID z tabeli `registration_keys`.
Aby wygenerować klucz testowy lokalnie w PostgreSQL:

```bash
docker exec -it flock-and-roll-db psql -U flock_and_roll -d flock_and_roll -c "INSERT INTO registration_keys (key, note, created_at, updated_at) VALUES (gen_random_uuid(), 'dev', now(), now()) RETURNING key;"
```

### 5. Uruchomienie aplikacji i testów

Uruchom lokalny serwer deweloperski:

```bash
php artisan serve
```

Uruchom pełny zestaw testów Pest (na bazie `flock_and_roll_test` zdefiniowanej w `phpunit.xml`):

```bash
php artisan test
```

Opcjonalnie uruchom sprawdzenie stylu i statycznej analizy (`composer test` uruchamia Pint, PHPStan i testy Pest):

```bash
composer lint:check
composer types:check
```

---

## Architektura i workflow AI

### Separacja warstw domenowych

- Cała logika biznesowa i zasady gry znajdują się w `app/Domain/Game/`:
  - `Enums/` – typy wyliczeniowe (np. gatunki zwierząt, ścianki kostek, tryby i fazy gry)
  - `DTO/` – silnie typowane obiekty mapujące kolumnę `games.state` (`JSONB`)
  - `Services/` – serwisy domenowe obsługujące mutacje stanu partii
- Każda operacja zmieniająca stan gry wykonywana jest wewnątrz `DB::transaction()` z blokadą pesymistyczną (`lockForUpdate()`).
- Komponenty Livewire (SFC) i kontrolery pełnią wyłącznie rolę cienkiej warstwy UI/HTTP.

### Konfiguracja agentów i skille (`.agent/skills/`)

Repozytorium korzysta z reguł projektu w `.agent/rules/laravel-flock-and-roll-rules.md` oraz pętli 4 ról zdefiniowanych jako skille w `.agent/skills/<nazwa>/SKILL.md`:

1. **`requirement-planner`** (`.agent/skills/requirement-planner/SKILL.md`) – analizuje wymagania z Lineara i przygotowuje atomowe plany implementacji w `plans/<NNN>-<slug>.md` bez modyfikacji kodu.
2. **`implementer`** (`.agent/skills/implementer/SKILL.md`) – implementuje zadania zgodnie z planem i regułami projektu, weryfikuje zmianę testami Pest oraz obsługuje poprawki z Code Review.
3. **`reviewer`** (`.agent/skills/reviewer/SKILL.md`) – przeprowadza niezależny audyt zmian w branchu lub Pull Requeście pod kątem reguł projektu i zasad gry, publikując review na GitHubie.
4. **`skill-learner`** (`.agent/skills/skill-learner/SKILL.md`) – analizuje zatwierdzone/zmergowane Pull Requesty, wyciąga powtarzalne wzorce z Code Review i zapisuje je jako skille lub aktualizacje reguł.

### Konwencja commitów i branchy

- Nazwa brancha odpowiada kodowi zadania z Lineara (np. `sup-14`).
- Każdy commit stosuje format:
  ```text
  [<KOD-ZADANIA>] <krótki opis zmiany>
  ```
  Przykład: `[SUP-14] Update README.md with Flock & Roll setup and architecture`

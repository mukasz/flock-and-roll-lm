# Plan 003: Konfiguracja Dockera i plików wdrożeniowych pod Render.com

- **Powiązane zadanie Linear:** [SUP-10](https://linear.app/superfarmer-lite-lm/issue/SUP-10/infra-konfiguracja-dockera-i-plikow-wdrozeniowych-pod-rendercom)
- **Nazwa brancha:** `sup-10`

## Cel i zakres

Przygotowanie repozytorium `flock-and-roll-lm` do produkcyjnego budowania i uruchamiania w kontenerze Docker (`php:8.4-fpm-alpine` + `nginx`) na platformie Render.com z bazą danych Neon (Serverless PostgreSQL). PR dostarcza multi-stage `Dockerfile`, `.dockerignore`, konfigurację Nginx i skrypt startowy `docker/entrypoint.sh`, deklaratywny Blueprint `render.yaml` oraz konfigurację zaufanych proxy i wymuszania HTTPS w Laravelu.

## Lista plików do utworzenia / modyfikacji

1. `Dockerfile` (nowy)
   - **Stage 1 (`node:22-slim` jako `assets`):**
     - `WORKDIR /app`
     - Kopiuje `package.json`, `package-lock.json`, wykonuje `npm ci`.
     - Kopiuje zasoby frontendowe (`resources/`, `vite.config.js`, `public/` jeśli potrzebne dla buildu) i uruchamia `npm run build` (`vp build` z `vite-plus` – obraz `node:22-slim` oparty o glibc zapewnia pełną kompatybilność z binarkami `@tailwindcss/oxide-linux-x64-gnu` i `lightningcss-linux-x64-gnu`).
   - **Stage 2 (`php:8.4-fpm-alpine` jako `app`):**
     - Zgodność z `"php": "^8.4"` w `composer.json` i `composer.lock`.
     - Instaluje pakiety systemowe (`nginx`, `gettext` dla `envsubst`, `postgresql-dev`, `libzip-dev`, `libpng-dev`, `libjpeg-turbo-dev`, `freetype-dev`, `oniguruma-dev`, `icu-dev`) oraz rozszerzenia PHP: `pdo_pgsql`, `pgsql`, `mbstring`, `exif`, `pcntl`, `bcmath`, `gd`, `zip`, `opcache`.
     - Kopiuje binarkę `composer` z `composer:2`.
     - `WORKDIR /var/www/html`
     - Kopiuje `composer.json` i `composer.lock`, uruchamia `composer install --no-dev --optimize-autoloader --no-interaction --no-scripts`.
     - Kopiuje kod aplikacji oraz zbudowane assety z etapu `assets` (`--from=assets /app/public/build ./public/build`).
     - Uruchamia `composer dump-autoload --optimize --no-dev` oraz `php artisan package:discover --ansi` (bez dev-zależności).
     - Kopiuje `docker/nginx/default.conf.template` do `/etc/nginx/templates/default.conf.template` oraz `docker/entrypoint.sh` do `/usr/local/bin/entrypoint.sh` (`chmod +x`).
     - Ustawia właściciela (`chown -R www-data:www-data storage bootstrap/cache`) i uprawnienia zapisu dla `storage/` oraz `bootstrap/cache/`.
     - `EXPOSE 8080` (domyślny fallback dla `$PORT`).
     - `ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]`.

2. `.dockerignore` (nowy)
   - Wyklucza: `.git/`, `.github/`, `.agent/`, `plans/`, `tests/`, `node_modules/`, `vendor/`, `.env`, `.env.*` (z wyjątkiem `.env.example` jeśli potrzebny), `storage/*.key`, `storage/logs/*`, `storage/framework/cache/*`, `storage/framework/sessions/*`, `storage/framework/views/*`, `public/build/`, `public/hot`, `.phpunit.result.cache`, `docker-compose.yml`.

3. `docker/nginx/default.conf.template` (nowy)
   - Konfiguracja serwera `nginx` nasłuchującego na `${PORT}` (`listen ${PORT};`).
   - `root /var/www/html/public;` oraz `index index.php;`.
   - Obsługa statycznych assetów (`location /build/`) z długim cache (`expires max; add_header Cache-Control "public, immutable";`).
   - `location / { try_files $uri $uri/ /index.php?$query_string; }`.
   - `location ~ \.php$` przekazujący żądania przez `fastcgi_pass 127.0.0.1:9000;` z `SCRIPT_FILENAME $realpath_root$fastcgi_script_name` oraz wyłączonym ujawnianiem wersji (`server_tokens off;`).

4. `docker/entrypoint.sh` (nowy, `chmod +x`)
   - `#!/bin/sh` + `set -e`
   - Ustawia domyślny port `PORT="${PORT:-8080}"` i podstawia go w konfiguracji Nginx:
     `envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/http.d/default.conf`
   - Jeśli istnieje plik `.env` nie jest wymagany (zmienne pochodzą ze środowiska kontenera Render.com).
   - Wykonuje cache Laravela:
     - `php artisan config:cache`
     - `php artisan route:cache`
     - `php artisan view:cache`
   - Uruchamia migracje bazodanowe:
     - `php artisan migrate --force`
   - Startuje `php-fpm -D` w tle oraz `exec nginx -g "daemon off;"` jako główny proces kontenera (PID 1).

5. `render.yaml` (nowy)
   - Blueprint Render.com definiujący usługę `web`:
     - `type: web`
     - `name: flock-and-roll-lm`
     - `runtime: docker`
     - `plan: free`
     - `region: frankfurt`
     - `branch: main`
     - `healthCheckPath: /up`
     - `envVars`:
       - `APP_ENV: production`, `APP_DEBUG: false`, `LOG_CHANNEL: stderr`, `SESSION_DRIVER: database`, `CACHE_STORE: database`, `QUEUE_CONNECTION: database`
       - `APP_KEY` z `generateValue: true`
       - `DB_CONNECTION: pgsql`, `DB_PORT: 5432`, `DB_SSLMODE: require`
       - Pola `sync: false` do uzupełnienia w panelu Render.com: `APP_URL`, `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` (lub opcjonalnie `DB_URL`).

6. `bootstrap/app.php` (modyfikacja)
   - Wewnątrz `->withMiddleware(function (Middleware $middleware): void { ... })` dodać:
     ```php
     $middleware->trustProxies(at: '*');
     ```

7. `app/Providers/AppServiceProvider.php` (modyfikacja)
   - Zaimportować `Illuminate\Support\Facades\URL`.
   - W metodzie `boot(): void` (lub `configureDefaults()`):
     ```php
     if ($this->app->isProduction()) {
         URL::forceScheme('https');
     }
     ```

8. `tests/Feature/HealthAndProxyTest.php` (nowy)
   - Testy w Pest weryfikujące endpoint `/up`, zaufane nagłówki proxy oraz wymuszanie schematu HTTPS na środowisku produkcyjnym.

## Wpływ na bazę danych i współbieżność

- **Migracje:** Brak nowych migracji. `docker/entrypoint.sh` uruchamia istniejące migracje poprzez `php artisan migrate --force` przy każdym starcie kontenera (w `AppServiceProvider` działa już `DB::prohibitDestructiveCommands(app()->isProduction())`, co nie blokuje `migrate --force`, a chroni przed destrukcyjnymi komendami).
- **Połączenie z Neon PostgreSQL:** `config/database.php` obsługuje już zarówno osobne zmienne `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `DB_SSLMODE`, jak i `DB_URL`.
- **Transakcje i `games.state` (`JSONB`):** Brak zmian w logice gry, `DB::transaction()`, `lockForUpdate()` ani strukturze `games.state`.

## Plan testów w Pest (Checklist przypadków brzegowych)

Scenariusze do zaimplementowania w `tests/Feature/HealthAndProxyTest.php`:

- [ ] `it('returns ok from the health check endpoint')` – żądanie `GET /up` zwraca status `200`.
- [ ] `it('trusts forwarded proto headers from reverse proxy')` – żądanie `GET /` z nagłówkami `X-Forwarded-Proto: https` i `X-Forwarded-Host: flock-and-roll.onrender.com` rozpoznaje `$request->isSecure()` jako `true` oraz generuje adresy z `https://`.
- [ ] `it('forces https url scheme in production environment')` – po wywołaniu `URL::forceScheme('https')` (lub symulacji `app()->isProduction()`), `url('/lobby')` oraz `route(...)` generują linki zaczynające się od `https://`.

### Weryfikacja infrastrukturalna (poza Pest)
- [ ] `docker build -t flock-and-roll-lm .` buduje obraz bez błędów (zarówno etap `assets` z `vp build`, jak i etap `app` z PHP 8.4 + Nginx).
- [ ] Uruchomienie kontenera lokalnie z `PORT=10000` oraz zmiennymi PostgreSQL poprawnie przechodzi `entrypoint.sh` i odpowiada `200 OK` na `http://localhost:10000/up`.
- [ ] `composer ci:check` (`config:clear`, `pint --parallel --test`, `phpstan analyse`, `php artisan test`) przechodzi w 100% na zielono.

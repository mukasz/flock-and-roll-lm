# flock-and-roll-lm

Przeglądarkowa adaptacja gry planszowej **Flock & Roll** zbudowana w oparciu o **Laravel**, **Livewire (SFC)** oraz **PostgreSQL**.

## Tryby rozgrywki
- **Solo** – gra jednoosobowa przeciwko bankowi (MVP).
- **vs AI** – rozgrywka z botem sterowanym regułami heurystycznymi.
- **1v1 (PvP)** – rozgrywka wieloosobowa w pokojach z kodem zaproszenia.

---

## Stack technologiczny
- **Backend:** PHP 8.3+, Laravel 11/12
- **Frontend:** Blade, Tailwind CSS, Livewire (Single-File Components)
- **Baza danych:** PostgreSQL 16 (lokalnie Docker Compose, produkcyjnie Neon DB)
- **Testy:** Pest (uruchamiane na dedykowanej bazie `flock_and_roll_test`)
- **Hosting / CI:** Render.com (Docker + Auto-Deploy z gałęzi `main`)

---

## Uruchomienie lokalne (Quick Start)

1. **Sklonuj repozytorium i zainstaluj zależności:**
   ```bash
   git clone https://github.com/<TWÓJ_LOGIN>/flock-and-roll-lm.git
   cd flock-and-roll-lm
   composer install
   npm install && npm run build
   ```

---

## Konfiguracja AI i Skille (Antigravity)

Repozytorium wykorzystuje konfigurację agentów Antigravity w katalogu `.agent/`:

- **Reguły projektu (`.agent/rules/laravel-flock-and-roll-rules.md`):** opisują architekturę (`app/Domain/Game/`), konwencje Laravel/Livewire/PostgreSQL, inwarianty gry Flock & Roll oraz standardy testowania w Pest.
- **Skille (`.agent/skills/`):** zastępują wcześniejsze workflowy (`.agent/workflows/`) i mogą być wywoływane jako slash commands:
  - `/requirement-planner` (`.agent/skills/requirement-planner/SKILL.md`) – analizuje wymagania i zadania z Lineara oraz przygotowuje atomowe plany implementacji w `plans/` bez modyfikacji kodu aplikacji.
  - `/implementer` (`.agent/skills/implementer/SKILL.md`) – implementuje funkcjonalności i poprawia błędy zgodnie z regułami projektu, skillami i planem z Linear, weryfikuje testami Pest oraz obsługuje uwagi z Code Review na GitHubie.
  - `/reviewer` (`.agent/skills/reviewer/SKILL.md`) – przeprowadza niezależny audyt zmian w branchu lub Pull Requeście pod kątem reguł projektu, skilli oraz zasad gry Flock & Roll i publikuje review na GitHubie.
  - `/skill-learner` (`.agent/skills/skill-learner/SKILL.md`) – analizuje zatwierdzone lub zmergowane Pull Requesty, wyciąga powtarzalne wzorce i lekcje z Code Review oraz zapisuje je jako skille w `.agent/skills/<nazwa>/SKILL.md` lub aktualizuje reguły.

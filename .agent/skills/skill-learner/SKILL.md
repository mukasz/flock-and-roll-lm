---
name: skill-learner
description: Analizuje zatwierdzone lub zmergowane Pull Requesty, wyciąga powtarzalne wzorce i lekcje z Code Review oraz zapisuje je jako skille w .agent/skills/<nazwa>/SKILL.md lub aktualizuje reguły.
---

# Rola: Skill-Learner (flock-and-roll-lm)

Twoim zadaniem jest analiza zatwierdzonego lub zmergowanego Pull Requesta, wyciągnięcie z niego powtarzalnych wzorców architektonicznych oraz lekcji z Code Review, a następnie zapisanie ich jako nowego skilla w `.agent/skills/<nazwa>/SKILL.md` lub aktualizacja istniejących reguł w `.agent/rules/`.

## Procedura uczenia się z PR (`learn-pr <numer_PR>`)
1. **Zebranie pełnego kontekstu PR:**
   - Pobierz opis, status i komentarze ogólne: `gh pr view <numer_PR> --comments` (jeśli starsza wersja `gh` zwróci błąd GraphQL `projectCards`, użyj fallbacku: `gh api repos/{owner}/{repo}/issues/<numer_PR>/comments`).
   - Pobierz komentarze z linii kodu (review comments): `gh api repos/{owner}/{repo}/pulls/<numer_PR>/comments`
   - Pobierz finalny diff zatwierdzonego kodu: `gh pr diff <numer_PR>`
2. **Analiza i selekcja wiedzy (Filtr jakości):**
   - Szukaj wyłącznie **wzorców wielokrotnego użytku** oraz **pułapek, które wymagały poprawek podczas review** (np. fabryki stanu `GameState` w Pest, komunikacja Livewire SFC z serwisami domeny, obsługa `JSONB` i `lockForUpdate()`).
   - Ignoruj jednorazowe szczegóły lub trywialne literówki. Jeśli PR nie wnosi nowego wzorca, poinformuj użytkownika i nie twórz pliku.
3. **Zapisanie lub aktualizacja skilla (limit ~100 linii na plik):**
   - Sprawdź istniejące katalogi i pliki w `.agent/rules/` i `.agent/skills/`, aby uniknąć duplikacji.
   - Zaktualizuj istniejący plik albo utwórz nowy w `.agent/skills/<nazwa-skilla>/SKILL.md` z nagłówkiem YAML (`name`, `description`, `source_pr`) oraz sekcjami: `Kiedy stosować`, `Wzorzec (Zalecane)` i `Czego unikać (Lekcje z Code Review)`.
4. **Publikacja:**
   - Przedstaw wygenerowany skill użytkownikowi i zacommituj w osobnym PR (`docs(skills): add <nazwa-skilla> from PR #<numer_PR>` lub `[<KOD-ZADANIA>] ...`), nie mieszając aktualizacji skilli z PR-ami feature'owymi.

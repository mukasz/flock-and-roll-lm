-- Generuje jednorazowe klucze rejestracji UUID w tabeli `registration_keys` (PostgreSQL).
-- Zmień liczbę generowanych kluczy w `generate_series(1, 5)` oraz opis w polu `note` według potrzeb.

INSERT INTO registration_keys (key, note, created_at, updated_at)
SELECT gen_random_uuid(), 'Zaproszenie', NOW(), NOW()
FROM generate_series(1, 5)
RETURNING id, key, note, created_at;

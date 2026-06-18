# Wdrożenie aplikacji na zwykły hosting PHP

## Wymagania

- PHP 8.1+ albo 8.2+
- MySQL/MariaDB
- rozszerzenia PHP: `pdo_mysql`, `curl`, `mbstring`, `fileinfo`
- możliwość uruchamiania crona
- Apache z `.htaccess` i `mod_rewrite`

## Co wrzucić na serwer

Najprościej wrzuć całą zawartość paczki do podfolderu, np.:

```text
public_html/creative-ai/
```

Wtedy aplikacja powinna działać pod adresem:

```text
https://twojadomena.pl/creative-ai/
```

Nie wrzucaj lokalnych testowych plików spoza paczki, szczególnie:

```text
app/config/ai.local.php
app/storage/jobs/*
app/storage/feeds/*
app/storage/logs/*
test.xml
testBIGDATA.xml
```

## Konfiguracja bazy

Na serwerze edytuj:

```text
config/database.php
```

Ustaw dane z panelu hostingu:

```php
'host' => 'localhost',
'port' => 3306,
'database' => 'nazwa_bazy',
'username' => 'uzytkownik_bazy',
'password' => 'haslo_bazy',
'charset' => 'utf8mb4',
```

Jeżeli masz SSH, uruchom migrację:

```bash
php scripts/migrate.php
```

Jeżeli hosting nie pozwala uruchamiać komend przez SSH, użyj phpMyAdmin:

1. Wejdź do phpMyAdmin.
2. Wybierz bazę danych aplikacji.
3. Otwórz zakładkę `SQL` albo `Import`.
4. Wklej lub zaimportuj plik:

```text
database/schema.sql
```

5. Po imporcie powinny istnieć tabele:

```text
jobs
job_items
job_files
```

## Konfiguracja OpenAI

Na serwerze utwórz plik:

```text
config/ai.local.php
```

Możesz skopiować wzór:

```text
config/ai.local.example.php
```

Minimalna wersja:

```php
<?php
declare(strict_types=1);

return [
    'provider' => 'openai',
    'openai_api_key' => 'TWÓJ_KLUCZ',
    'image_quality' => 'medium',
    'openai_use_reference_image' => true,
];
```

## Konfiguracja produkcyjna

W `config/app.php` na produkcji zalecane jest:

```php
'allow_private_network_urls' => false,
'enable_local_browser_worker' => false,
```

Lokalnie mieliśmy `allow_private_network_urls => true`, ale na serwerze publicznym to ryzyko SSRF. Publiczne linki do zdjęć produktów i feedów XML nadal będą działać.

## Cron

Dodaj dwa zadania cron:

```bash
* * * * * php /pełna/ścieżka/public_html/creative-ai/cron/process_jobs.php 5
*/30 * * * * php /pełna/ścieżka/public_html/creative-ai/cron/cleanup.php
```

Jeżeli hosting ma długie generowanie i cron co minutę ubija proces, ustaw `process_jobs.php 1`. Wolniej, ale stabilniej.

## Uprawnienia katalogów

Katalogi muszą być zapisywalne przez PHP:

```text
storage/
storage/jobs/
storage/feeds/
storage/logs/
storage/rate_limits/
storage/tmp/
```

Typowo wystarczy `755`, czasem na hostingu współdzielonym trzeba `775`.

## Pierwszy test po uploadzie

1. Otwórz aplikację w przeglądarce.
2. Sprawdź, czy ładuje się CSS i JS.
3. Wejdź w:

```text
https://twojadomena.pl/creative-ai/api/jobs/list?limit=1
```

Poprawna odpowiedź to JSON, np.:

```json
{"jobs":[]}
```

Jeżeli dostajesz błąd 500, najczęstsze przyczyny to:

```text
złe dane w config/database.php
brak tabel w bazie
brak pdo_mysql
brak zapisu do storage/
```

4. Wgraj mały XML albo dodaj jeden produkt manualnie.
5. Utwórz job.
6. Poczekaj na cron.
7. Pobierz ZIP.

## Ważne

Nie testuj od razu dużego XML i wielu wariantów. Najpierw jeden produkt i jeden wariant. Budżet OpenAI kontrolujemy rozmiarem XML oraz liczbą wariantów.

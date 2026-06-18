# Frontend MVP

Statyczny frontend nowej aplikacji pod zwykły hosting WordPress/PHP.

## Uruchomienie

Otwórz:

```text
app/public/index.html
```

albo wrzuć zawartość `app/public/` do podfolderu hostingu, np.:

```text
https://domena.pl/app/
```

Przy otwarciu pliku lokalnie przez `file://` frontend używa mocka JS.
Przy uruchomieniu przez `http://` albo `https://` frontend próbuje użyć endpointów PHP z `app/public/api/`.

## Aktualny zakres

- manualne dodawanie produktów;
- tryb Feed XML z mockowanym podglądem produktów;
- wybór produktów z feedu przed utworzeniem zadania;
- wyszukiwanie produktów w podglądzie XML;
- szybkie zaznaczanie i odznaczanie widocznych produktów z XML;
- do 5 produktów;
- do 4 obrazów na produkt;
- wybór celu kreacji;
- wybór placementu reklamowego;
- wybór stylu wizualnego i scenerii;
- wybór liczby wariantów;
- pola reklamowe: nagłówek, benefit, CTA, promocja;
- opcja spójnej serii dla wielu produktów;
- opcja zachowania opakowania i etykiety;
- dodatkowe wytyczne tekstowe;
- lokalny podgląd obrazów;
- walidacja podstawowa;
- mockowany przebieg joba;
- payload wypisywany w konsoli przeglądarki;
- historia ostatnich jobów;
- podgląd wygenerowanych plików w panelu wyników;
- porównanie zdjęcia wejściowego i wygenerowanej kreacji;
- otwieranie pojedynczego PNG z poziomu panelu wyników;
- liczba pobranych plików wejściowych i wyników per produkt.

## Docelowe podpiecie PHP

W `public/assets/app.js` jest wydzielony `apiClient`. Na teraz działa jako mock, ale jego metody odpowiadają przyszłym endpointom PHP:

```text
POST /app/api/xml/preview
POST /app/api/jobs/start
GET  /app/api/jobs/status?token=...
GET  /app/api/jobs/download?token=...
GET  /app/api/jobs/list
GET  /app/api/jobs/file?token=...&path=...
```

Obecna funkcja `previewXmlFeed()` używa `apiClient.previewXml()`, czyli mocka przyszłego endpointu `POST /app/api/xml/preview`.
Docelowo PHP zwróci `feed_token` i listę produktów z polami `item_id`, `name`, `product_url`, `image_urls`, `price`, `brand`, `category`.

Obecna funkcja `startJobFlow()` używa:

```text
apiClient.startJob()
apiClient.getStatus()
apiClient.download()
```

Po zakończeniu mockowanego joba pojawia się link `Pobierz ZIP`.

## Backend mock PHP

Dodane endpointy:

```text
public/api/xml/preview.php
public/api/jobs/start.php
public/api/jobs/status.php
public/api/jobs/download.php
public/api/jobs/cancel.php
public/api/jobs/list.php
public/api/jobs/file.php
```

Plik `public/.htaccess` mapuje przyjazne ścieżki:

```text
/app/api/xml/preview
/app/api/jobs/start
/app/api/jobs/status?token=...
/app/api/jobs/download?token=...
/app/api/jobs/cancel
/app/api/jobs/list
/app/api/jobs/file?token=...&path=...
```

Na tym etapie backend zapisuje joby, produkty i pliki w MySQL.
Feedy XML nadal mają kopię JSON pod `app/storage/feeds/`, a uploadowane obrazy są trzymane w `app/storage/jobs/`.

Konfiguracja backendu mock znajduje się poza katalogiem publicznym:

```text
app/config/app.php
app/config/database.php
```

Migracja bazy:

```powershell
php app/scripts/migrate.php
```

Domyślna lokalna baza:

```text
creative_generator
```

Backend ma proste limity techniczne i rate limiting w `app/config/app.php`:

```text
max_upload_bytes
rate_limit_window_seconds
rate_limit_max_requests
rate_limit_max_job_starts
allow_private_network_urls
```

Limity generowania produktów i wariantów są wyłączone:

```php
'max_job_products' => 0,
'max_total_variants' => 0,
'max_preview_products' => 0,
```

Wartość `0` oznacza brak limitu po stronie aplikacji. Zakres generowania kontrolujemy przez przygotowanie okrojonego XML po stronie użytkownika.

Na produkcji `allow_private_network_urls` powinno zostać ustawione na `false`, żeby URL feedu lub zdjęcia nie mógł wskazywać na prywatną sieć hostingu.

Anulowanie joba:

```text
POST /app/api/jobs/cancel
{ "token": "job_..." }
```

Dla trybu manualnego `apiClient.startJob()` wysyła `multipart/form-data`.
PHP zapisuje obrazy wejściowe w:

```text
app/storage/jobs/<job_token>/input/<product_id>/
```

Dla trybu XML `apiClient.startJob()` wysyła JSON, bo obrazy z linków feedu będą pobierane po stronie backendu w późniejszym etapie.

Cron pobiera obrazy z `image_urls` dla jobów XML w etapie `upload`.
Pobrane pliki trafiają do:

```text
app/storage/jobs/<job_token>/input/<item_id>/
```

Ich metadane są zapisywane w `job_files` jako `type=input`, a pliki wejściowe trafiają potem do ZIP-a.
Backend nie ufa liście produktów XML przesłanej z frontendu. Dla XML używa `feed_token` i `selectedProductIds`, a produkty odczytuje z zapisanego feedu po stronie serwera.

W trybie developerskim można testować lokalne linki XML/obrazów przez:

```php
'allow_private_network_urls' => true,
```

Na produkcji ta opcja powinna wrócić do `false`.

Lokalny serwer PHP do testów:

```powershell
php -d display_errors=0 -d upload_tmp_dir=app/storage/tmp -S 127.0.0.1:8000 -t app/public app/public/router.php
```

Adres aplikacji:

```text
http://127.0.0.1:8000/
```

Procesor kolejki/cron:

```powershell
php app/cron/process_jobs.php 20
```

Jedno uruchomienie przesuwa aktywne joby o jeden etap. Po etapie `generate` backend tworzy ZIP:

```text
app/storage/jobs/<job_token>/kreacje_<job_token>.zip
```

Lokalnie, podczas pracy przez serwer PHP na `127.0.0.1`, frontend potrafi sam uruchamiać pojedyncze kroki workera przez:

```text
POST /app/api/dev/process
```

Ten endpoint jest tylko do testów z przeglądarki, działa wyłącznie z `localhost` i wymaga:

```php
'enable_local_browser_worker' => true,
```

Dzięki temu test od wgrania XML do pobrania ZIP można zrobić po samym uruchomieniu serwera PHP:

```powershell
php -d display_errors=0 -d upload_tmp_dir=app/storage/tmp -S 127.0.0.1:8003 -t app/public app/public/router.php
```

Na produkcji zadania powinien przetwarzać cron, a lokalny browser worker powinien być wyłączony.

ZIP zawiera teraz:

```text
manifest.json
input/<product_id>/
output/<product_id>/
products/<product_id>/product.json
```

PHP w lokalnym XAMPP nie ma aktywnego `ZipArchive`, więc MVP ma prosty writer ZIP bez kompresji. Na hostingu z `ext-zip` można go później wymienić na `ZipArchive`.

Skrypt developerski do przetworzenia konkretnego joba do końca:

```powershell
php app/scripts/process_until_complete.php <job_token> 10
```

Test kilku jobów XML uruchomionych obok siebie:

```powershell
php app/scripts/test_parallel_xml_jobs.php http://127.0.0.1:8001 http://127.0.0.1:8017/test-feed-local-image.xml 3 10
```

Test błędnego obrazu z XML:

```powershell
php app/scripts/test_parallel_xml_jobs.php http://127.0.0.1:8001 http://127.0.0.1:8017/test-feed-bad-image.xml 1 8
```

Test walidacji uploadu manualnego:

```powershell
php app/scripts/test_upload_validation.php http://127.0.0.1:8001
```

Sprawdza poprawny PNG, tekst podszyty pod PNG, za duży plik oraz za dużo plików dla jednego produktu.

Logi diagnostyczne workera i błędów API trafiają do:

```text
app/storage/logs/YYYY-MM-DD.log
```

Cleanup starych jobów/feedów:

```powershell
php app/cron/cleanup.php
```

Czas przechowywania ustawia `retention_hours` w:

```text
app/config/app.php
```

## AI mock

Konfiguracja AI:

```text
app/config/ai.php
```

Serwis:

```text
app/src/Services/AiService.php
```

Na razie `provider` jest ustawiony na `mock`. Cron generuje pliki SVG w:

```text
app/storage/jobs/<job_token>/output/<product_id>/
```

To symuluje przyszłe wyniki OpenAI `gpt-image-2`, ale bez używania klucza API.

## OpenAI

Kod ma już przygotowaną ścieżkę `provider=openai`:

```text
app/src/Services/OpenAiTextClient.php
app/src/Services/OpenAiImageClient.php
```

Klienci używają:

```text
POST /v1/responses
POST /v1/images/generations
POST /v1/images/edits
```

Domyślnie aplikacja pozostaje w trybie `mock`. Aby włączyć OpenAI, ustaw:

```powershell
$env:OPENAI_API_KEY="..."
```

albo utwórz lokalny plik:

```text
app/config/ai.local.php
```

na podstawie:

```text
app/config/ai.local.example.php
```

W `ai.local.php` ustaw:

```php
'provider' => 'openai',
'openai_api_key' => '...',
```

Na czas pierwszych testów budżetowych zostaw:

```php
'image_quality' => 'low',
'openai_max_images_per_job' => 0,
'openai_use_reference_image' => true,
```

Wartość `openai_max_images_per_job = 0` oznacza brak aplikacyjnego limitu liczby obrazów. Koszt kontrolujemy przez liczbę produktów i wariantów w formularzu oraz przez okrojony XML.
Domyślnie przed generowaniem obrazu działa prompt enhancer:

```php
'openai_use_prompt_enhancer' => true,
'prompt_enhancer_max_output_tokens' => 1400,
```

Pipeline OpenAI wygląda teraz tak:

```text
formularz + XML + referencje
-> gpt-5-mini przez Responses API buduje finalny prompt obrazowy
-> gpt-image-2 generuje albo edytuje obraz na podstawie finalnego promptu
```

Jeżeli prompt enhancer zwróci błąd, job zatrzyma się przed generowaniem obrazu, żeby nie zużywać budżetu na słabszy surowy prompt. Finalny prompt i surowy prompt techniczny są zapisywane w `result_json` przy wyniku jako `prompt` i `raw_prompt`.
Jeżeli pierwszy test z obrazem referencyjnym zostanie odrzucony przez safety system, można tymczasowo ustawić:

```php
'openai_use_reference_image' => false,
```

Wtedy test sprawdza samo generowanie obrazu z promptu, bez endpointu edycji obrazu.

Pierwszy udany test OpenAI:

```text
job_20260612113330_9eea2cd804
```

Wynik:

```text
app/storage/jobs/job_20260612113330_9eea2cd804/output/openai_generation_test_1/openai_generation_test_1_variant_1.png
```

Test wykonano wtedy z `openai_use_reference_image=false`, `image_quality=low` i limitem `openai_max_images_per_job=1`.

Pierwszy udany test OpenAI z obrazem referencyjnym z XML:

```text
job_20260612115113_069b6cad05
```

Źródło:

```text
E:\node\test.xml
```

Wynik:

```text
app/storage/jobs/job_20260612115113_069b6cad05/output/2992742/2992742_variant_1.png
```

Test wykonano wtedy z `OPENAI_USE_REFERENCE_IMAGE=true`, `image_quality=low` i limitem `openai_max_images_per_job=1`.

Prompt OpenAI został doprecyzowany pod tryb referencyjny:

- zachowanie realnego opakowania i proporcji produktu;
- niewymyślanie innej marki/opakowania;
- oddzielenie tekstów reklamowych od etykiety produktu;
- używanie dokładnych polskich tekstów z briefu;
- unikanie losowych liter i zniekształconych napisów.

Sprawdzenie konfiguracji:

```powershell
php app/scripts/check_ai.php
```

W trybie `openai` cron zapisze pliki PNG w katalogu outputów zamiast mockowych SVG.

Nie dodajemy klucza OpenAI do frontendu. Integracja z OpenAI zostaje po stronie PHP.
Warstwa tekstowa korzysta z OpenAI Responses API zgodnie z oficjalnym przewodnikiem: https://developers.openai.com/api/docs/guides/text

## Kodowanie

Projekt zakłada UTF-8 i normalne polskie znaki w interfejsie oraz dokumentacji.

`index.html` zawiera:

```html
<meta charset="utf-8">
```

Docelowy payload zawiera `creativeBrief`, czyli zestaw danych dla OpenAI:

```text
cel kampanii
placement i aspect ratio
styl wizualny
sceneria
liczba wariantów
nagłówek
benefit
CTA
promocja
kolory marki
dodatkowe wytyczne
```

Pola tekstowe reklamy są opcjonalne. Jeśli `nagłówek`, `benefit`, `CTA` i `promocja` są puste, prompt wymusza kreację bez tekstów reklamowych, np. sam produkt na innym tle. Pole `kolory marki` służy do trzymania spójności wizualnej z identyfikacją firmy, np. różowo-czarna marka nie powinna nagle dostać zielonych akcentów.

Formularz ma też opcjonalny upload `Referencja stylu postów`. To globalny plik dla całego joba, używany jako wzór układu, kolorystyki, typografii, kontrastu i ogólnego klimatu istniejących postów marki. Prompt rozdziela role obrazów: zdjęcie produktu zachowuje tożsamość produktu, a referencja stylu wpływa tylko na kierunek wizualny. Model nie powinien kopiować z referencji stylu cudzych tekstów, ofert, logo, claimów ani produktów.

Przy `gpt-image-2` referencja stylu jest wysyłana razem ze zdjęciem produktu do endpointu edycji obrazów. To poprawia spójność, ale zwiększa koszt wejściowy, bo dodatkowy obraz referencyjny jest analizowany przez model.

Formularz ma też opcjonalny upload `Logo marki`. To osobna referencja globalna dla joba. Prompt używa jej do rozpoznania znaku, kolorów i proporcji logo oraz ewentualnego umieszczenia małego elementu brandingowego w kreacji. Logo nie powinno zastępować produktu, być używane jako duży wzór tła ani być zniekształcane.

Limit wyboru produktów z XML został zdjęty. Prompt wymusza fotorealistyczne produkty, tła, sceny, rekwizyty i ludzi; projektowe mogą być tylko elementy warstwy reklamowej, np. copy, CTA, badge albo układ graficzny.

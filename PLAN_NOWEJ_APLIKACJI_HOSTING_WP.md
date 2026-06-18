# Plan nowej aplikacji pod zwykły hosting WordPress/PHP

Data notatki: 2026-06-07

## Standard kodowania i języka

W tym projekcie używamy UTF-8 i normalnych polskich znaków w interfejsie, dokumentacji oraz tekstach użytkowych.

HTML powinien zawsze zawierać:

```html
<meta charset="utf-8">
```

## Cel

Stworzyć nową aplikację podobną funkcjonalnie do obecnego generatora, ale zaprojektowaną od początku pod zwykły hosting, na którym stoi WordPress. Nie kopiujemy obecnej aplikacji Python/Gemini/Redis, tylko wykorzystujemy wnioski z jej specyfikacji.

Docelowo aplikacja ma dzialac w podfolderze domeny, np.:

```text
https://domena.pl/app/
```

## Ustalenia z rozmowy

- Zwykły hosting WordPress zwykle nie jest dobrym miejscem na aplikacje typu Python/Node z procesem działającym stale w tle.
- Frontend może działać jako statyczna aplikacja w podfolderze WordPressa.
- Backend, jeśli jest potrzebny, powinien być zgodny ze zwykłym hostingiem: PHP + MySQL/MariaDB + cron.
- Nie należy umieszczać klucza OpenAI API w kodzie frontendowym, bo użytkownik może go podejrzeć w przeglądarce.
- Jeśli aplikacja używa AI, wywołania do OpenAI powinny iść przez backend PHP.
- Przy wielu użytkownikach potrzebne są osobne joby, tokeny dostępu, kolejka i limity.
- Zamiast Redis/workera działającego stale użyjemy MySQL jako kolejki i cron jako procesora zadań.
- GPT Image 2 jest dobrym kandydatem do generowania lub edycji obrazów zamiast Gemini.

## Rekomendowany stack

```text
Frontend:
- HTML/CSS/JS albo Vue/React z buildem statycznym

Backend:
- PHP 8.2+
- lekki MVC albo CodeIgniter 4

Baza:
- MySQL/MariaDB

Praca w tle:
- cron hostingowy

AI:
- OpenAI API
- model tekstowo-wizyjny do analizy produktu i promptów
- gpt-image-2 do generowania/edycji obrazów

Pliki:
- lokalny katalog storage na hostingu
```

## Proponowana architektura katalogów

Wariant lekki MVC bez ciężkiego frameworka:

```text
/app/
  public/
    index.php
    assets/
      app.js
      styles.css
  src/
    Controllers/
      AppController.php
      JobController.php
      UploadController.php
      StatusController.php
      DownloadController.php
    Models/
      Job.php
      JobItem.php
      JobFile.php
    Services/
      AiService.php
      ImageService.php
      XmlParserService.php
      StorageService.php
      QueueService.php
      ZipService.php
      CleanupService.php
    Support/
      Database.php
      Response.php
      Validator.php
  cron/
    process_jobs.php
    cleanup.php
  storage/
    jobs/
  config/
    app.php
    database.php
```

Wariant jako plugin WordPress:

```text
/wp-content/plugins/ai-product-generator/
  ai-product-generator.php
  src/
  assets/
  templates/
  cron/
```

## Rekomendacja techniczna

Na start najlepszy będzie wariant:

```text
lekki PHP MVC + MySQL + cron + frontend JS
```

CodeIgniter 4 jest dobrym wyborem, jeśli hosting ma Composer i da się poprawnie ustawić katalog publiczny. Laravel ma sens tylko na lepszym hostingu z SSH/Composer/cron i większą kontrolą konfiguracji.

## Model działania aplikacji

1. Użytkownik otwiera aplikację w podfolderze, np. `/app/`.
2. Użytkownik wybiera źródło produktów: ręczny upload albo feed XML.
3. Przy ręcznym uploadzie użytkownik dodaje zdjęcia produktów.
4. Przy feedzie XML użytkownik podaje URL feedu albo wgrywa plik XML.
5. Backend PHP czyta XML i zwraca frontendowi podgląd produktów.
6. Użytkownik wybiera konkretne produkty z listy, np. po `item_id`, nazwie, kategorii lub miniaturze.
7. Użytkownik ustawia brief reklamy: cel, placement, styl, scenerię, copy, CTA, promocję i liczbę wariantów.
8. Backend PHP zapisuje dane wejściowe i tworzy rekord `job` w MySQL.
9. Backend zwraca `job_token`.
10. Frontend odpytuje status przez API.
11. Cron pobiera zadania z bazy i przetwarza je etapami.
12. Dla źródła XML backend pobiera zdjęcia produktów z linków, waliduje je i zapisuje lokalnie.
13. Backend wysyła do OpenAI produkt, obrazy i `creativeBrief`.
14. Backend zapisuje obrazy wynikowe w osobnym katalogu joba.
15. Po zakończeniu backend tworzy ZIP.
16. Użytkownik pobiera wynik po prywatnym tokenie.
17. Cleanup usuwa stare joby i pliki.

## API aplikacji

Minimalne endpointy:

```text
GET  /app/
POST /app/api/xml/preview
POST /app/api/jobs/start
GET  /app/api/jobs/status?token=...
GET  /app/api/jobs/download?token=...
POST /app/api/uploads
```

Opcjonalne endpointy:

```text
POST /app/api/jobs/cancel
GET  /app/api/jobs/estimate
```

### XML preview

Endpoint `POST /app/api/xml/preview` służy tylko do odczytania feedu i pokazania produktów użytkownikowi przed generowaniem.

Request może mieć jedną z dwóch form:

```text
xml_url=https://sklep.pl/feed.xml
```

albo upload pliku:

```text
xml_file=<plik XML>
```

Response:

```json
{
  "feed_token": "feed_abc123",
  "products": [
    {
      "item_id": "123",
      "name": "Produkt X",
      "product_url": "https://sklep.pl/produkt-x",
      "image_urls": [
        "https://sklep.pl/images/produkt-x.jpg"
      ],
      "price": "49.99 PLN",
      "brand": "Marka",
      "category": "Kategoria"
    }
  ]
}
```

Zasada produktowa:

```text
Nie generujemy automatycznie z pierwszych produktów z feedu. Najpierw pokazujemy listę i pozwalamy wybrać produkty.
```

## Baza danych

Tabela `jobs`:

```text
id
public_token
status
current_step
progress_current
progress_total
input_json
result_json
error_json
locked_until
started_at
finished_at
created_at
updated_at
```

Statusy:

```text
pending
processing
waiting_retry
complete
failed
cancelled
```

Tabela `job_items`:

```text
id
job_id
product_name
status
input_json
result_json
error_message
created_at
updated_at
```

Tabela `job_files`:

```text
id
job_id
job_item_id
type
path
original_name
mime_type
size_bytes
created_at
```

## Kolejka i cron

Nie używamy Redis. Kolejka jest w MySQL.

Cron:

```text
php /path/to/app/cron/process_jobs.php
```

Zasady:

- cron bierze ograniczoną liczbę zadań na jedno uruchomienie;
- zadanie jest blokowane przez `locked_until`;
- jedno zadanie nie powinno wykonywać zbyt dużo pracy w jednym przebiegu;
- duże zadania dzielimy na etapy;
- po timeoutach można wznowić przetwarzanie.

Przyklad etapow:

```text
parse_input
prepare_images
analyze_product
generate_image
save_result
build_zip
complete
```

## OpenAI

Użycie OpenAI:

- backend PHP trzyma `OPENAI_API_KEY`;
- frontend nigdy nie widzi klucza;
- backend wysyła obrazy i prompty do OpenAI;
- `gpt-image-2` służy do generowania/edycji obrazów;
- model tekstowo-wizyjny może służyć do analizy produktu i budowania promptów.

### Obrazy z XML: link czy plik

OpenAI może przyjmować obraz wejściowy jako URL w odpowiednim API, ale w naszej architekturze nie opieramy generowania wyłącznie na linkach z feedu.

Decyzja projektowa:

```text
PHP pobiera obrazy z linków XML, waliduje je, zapisuje lokalnie i dopiero wtedy wysyła do OpenAI.
```

Powody:

- link z feedu może wygasnąć;
- sklep może blokować pobieranie obrazu z zewnątrz;
- obraz może być za duży, uszkodzony albo w złym formacie;
- backend może zmniejszyć obraz i ujednolicić format;
- mamy kopię wejściową do ZIP-a;
- łatwiej debugować błędy per produkt;
- łatwiej pokazać użytkownikowi, które zdjęcie faktycznie zostało użyte.

W ZIP-ie zapisujemy zarówno wejście, jak i wynik:

```text
kreacje_job_<token>.zip
  manifest.json
  product_<item_id>/
    input/
      product.jpg
    output/
      product_meta-feed_v1.png
      product_meta-feed_v2.png
    product.json
```

Możliwe uproszczenie:

```text
zdjęcie produktu + styl 1 -> gpt-image-2 -> obraz 1
zdjęcie produktu + styl 2 -> gpt-image-2 -> obraz 2
```

To może być prostsze niż osobny etap analizy i osobny etap generowania.

## Wielu użytkowników naraz

Wymagane zabezpieczenia:

- każdy job ma unikalny `public_token`;
- każdy job ma osobny katalog w `storage/jobs/<token>/`;
- status i wyniki są dostępne tylko po tokenie;
- zadania są przetwarzane przez kolejkę;
- cron blokuje zadanie przed równoległym wykonaniem;
- ustawiamy limity na IP/sesję;
- ustawiamy limit aktywnych jobów globalnie;
- stare pliki są czyszczone automatycznie.

Przykladowe limity startowe:

```text
max 3 aktywne joby globalnie
max 1 aktywny job na IP
max 5 produktów na job
max 2-4 obrazy na produkt
max upload 20-50 MB na job
czas przechowywania wyników: 24h
```

## Bezpieczenstwo

Checklist bezpieczenstwa:

- [ ] Klucz OpenAI tylko po stronie PHP.
- [ ] Tokeny pobierania sa losowe i trudne do zgadniecia.
- [ ] Brak pobierania wyników po prostym `id=123`.
- [ ] Walidacja typu i rozmiaru uploadu.
- [ ] Walidacja nazw plików.
- [ ] Ochrona przed path traversal.
- [ ] Limit rozmiaru XML.
- [ ] Limit liczby produktów z XML.
- [ ] Walidacja URL-i do XML i obrazów.
- [ ] Tylko `http` i `https` dla zewnetrznych URL-i.
- [ ] SSRF protection dla pobierania zewnetrznych URL-i.
- [ ] Limity per IP/użytkownik.
- [x] Rate limit na endpointy API.
- [ ] Cleanup starych plików.
- [ ] Logowanie błędów bez ujawniania sekretów.

## MVP

Zakres pierwszej wersji:

- [x] Ekran aplikacji w `/app/`.
- [x] Tryb manualnego uploadu zdjęć.
- [x] Formularz produktu, briefu reklamy, placementu, stylu, copy i liczby wariantów.
- [x] Tryb Feed XML z mockowanym podglądem produktów.
- [x] Wybór produktów z feedu przed utworzeniem zadania.
- [x] Frontendowy mock `apiClient` dla `xml/preview`, `jobs/start`, `jobs/status`, `jobs/download`.
- [x] PHP mock endpointów API pod zwykły hosting.
- [x] Plikowy mock statusu joba i pobierania wyniku.
- [x] Backend PHP przyjmujący upload w trybie manualnym.
- [x] Utworzenie joba w MySQL.
- [x] Status joba po tokenie.
- [x] Cron przetwarzający joby etapami.
- [x] `AiService` w trybie mock.
- [x] Mockowe outputy SVG per produkt i wariant.
- [x] Klient OpenAI dla `gpt-image-2` przygotowany za flagą `provider=openai`.
- [x] Status API zwraca produkty i pliki wynikowe.
- [x] Frontend pokazuje podstawową listę wyników.
- [x] Cleanup cron dla starych jobów i feedów.
- [x] Pobieranie obrazów z linków XML do storage.
- [x] Obrazy z XML zapisywane w `job_files` i pakowane do ZIP-a.
- [x] Backend XML używa serwerowego feedu zamiast ufać produktom z frontendu.
- [x] Manualne uploady są mapowane do konkretnych produktów w `job_files`.
- [x] Serwerowe limity produktów, wariantów i uploadu.
- [x] Prosty rate limiting API.
- [x] Endpoint anulowania joba.
- [x] Przycisk anulowania joba w frontendzie.
- [ ] Integracja z OpenAI przez PHP.
- [ ] Wygenerowanie 1-2 obrazów dla produktu.
- [ ] Zapis wyników w katalogu joba.
- [x] Pobranie wyników jako ZIP.
- [ ] Cleanup starych jobów.

Po MVP:

- [ ] Import XML z pliku.
- [ ] Import XML z URL-a.
- [x] Pobieranie obrazów z feedu.
- [ ] Obsługa wielu produktów.
- [ ] Panel historii jobów.
- [ ] Logowanie użytkowników lub integracja z WordPress.
- [ ] Cennik/limity/kredyty.
- [ ] Lepszy system retry.
- [x] Podgląd wygenerowanych grafik w panelu wyników.
- [ ] Wybór najlepszych wygenerowanych grafik przed pobraniem.

## Decyzje do podjęcia

- [ ] Czy aplikacja ma być niezależna w `/app/`, czy jako plugin WordPress?
- [ ] Czy używamy czystego lekkiego MVC, CodeIgniter 4, czy innego frameworka?
- [ ] Czy pierwsze MVP ma obsługiwać XML, czy zaczynamy od manualnego uploadu?
- [ ] Czy generujemy 1, 2 czy więcej obrazów na produkt?
- [ ] Czy użytkownik ma mieć logowanie?
- [ ] Czy wyniki mają być przechowywane 24h, 48h czy dłużej?
- [ ] Jakie limity kosztowe ustawiamy na job i na IP?
- [ ] Jaki model tekstowo-wizyjny dobieramy do analizy promptów?

## Checklista wdrożenia

### Faza 1: projekt

- [x] Zdefiniować dokładny zakres MVP.
- [x] Wybrać wariant: osobna aplikacja PHP w podfolderze.
- [ ] Sprawdzić hosting: PHP version, MySQL, cron, Composer, limity uploadu, max execution time.
- [ ] Ustalić limity produktu: liczba obrazów, liczba produktów, rozmiar plików.
- [ ] Ustalić budżet API OpenAI i limity per użytkownik.

### Faza 2: fundament

- [x] Utworzyć strukturę katalogów aplikacji.
- [ ] Dodać pełny routing MVC.
- [x] Dodać lekki routing endpointów PHP.
- [x] Dodać konfigurację `.env` lub plik config poza publicznym dostępem.
- [x] Dodać połączenie z MySQL.
- [x] Utworzyć migracje/tabele.
- [x] Dodać podstawowy frontend.

### Faza 3: joby i storage

- [x] Dodać tworzenie joba.
- [x] Dodać generowanie `public_token`.
- [x] Dodać katalog storage per job.
- [x] Dodać upload plików.
- [x] Dodać status joba.
- [x] Dodać blokady `locked_until`.
- [x] Dodać cron processor.

### Faza 4: AI

- [x] Dodać `AiService`.
- [x] Dodać konfigurację AI bez klucza produkcyjnego.
- [ ] Dodać konfigurację `OPENAI_API_KEY`.
- [x] Dodać lokalny override `app/config/ai.local.php` ignorowany w git.
- [x] Dodać request testowy konfiguracji AI bez kosztów.
- [x] Przygotować generowanie obrazu przez `gpt-image-2` za flagą `provider=openai`.
- [x] Dodać bezpiecznik budżetowy `openai_max_images_per_job=1` dla pierwszych testów.
- [x] Dodać przełącznik `openai_use_reference_image` dla testu generowania bez obrazu referencyjnego.
- [x] Wykonać pierwszy udany test OpenAI `gpt-image-2` bez obrazu referencyjnego.
- [x] Wykonać pierwszy udany test OpenAI `gpt-image-2` z obrazem referencyjnym z `test.xml`.
- [x] Doprecyzować prompt OpenAI pod zachowanie opakowania, marki i czytelnych polskich tekstów.
- [x] Dodać w UI wyników porównanie zdjęcia wejściowego i wygenerowanej kreacji.
- [x] Dodać link do pojedynczego PNG z poziomu panelu wyników.
- [x] Dodać zapisywanie wyniku.
- [ ] Dodać obsługę błędów i retry.

### Faza 5: wyniki

- [x] Dodać listę wyników w statusie.
- [x] Dodać ZIP builder.
- [x] Dodać download po tokenie.
- [x] Dodać usuwanie ZIP po czasie albo cleanupem.
- [x] Dodać podstawowe komunikaty błędów dla użytkownika.
- [ ] Dodać pełniejsze komunikaty błędów per produkt i per wariant.

### Faza 6: produkcja

- [x] Dodać rate limiting.
- [x] Dodać limity per IP/sesję.
- [x] Dodać cleanup cron.
- [x] Dodać historię ostatnich jobów w UI.
- [x] Dodać endpoint listy jobów.
- [x] Dodać endpoint podglądu plików wynikowych po tokenie joba.
- [x] Dodać walidację URL-i XML i obrazów przed pobieraniem.
- [x] Dodać wyszukiwarkę produktów w podglądzie XML.
- [x] Dodać szybkie zaznaczanie i odznaczanie produktów z XML.
- [x] Pokazywać pliki wejściowe i wynikowe per produkt w statusie joba.
- [x] Przetestować lokalny XML z pobieraniem obrazów po `allow_private_network_urls => true`.
- [x] Dodać log diagnostyczny do `app/storage/logs/`.
- [x] Dodać skrypt testu kilku jobów XML obok siebie.
- [x] Przetestować kilka jednoczesnych jobów.
- [x] Przetestować błędny obraz z XML i oznaczanie joba jako `failed`.
- [x] Dodać walidację rzeczywistego MIME uploadu przez `finfo`.
- [x] Dodać skrypt testu walidacji uploadu manualnego.
- [x] Przetestować duże pliki i błędne pliki.
- [x] Przetestować limit liczby plików na produkt.
- [x] Pokazywać dokładniejsze komunikaty błędów API w UI.
- [ ] Przetestować przerwanie crona i wznowienie zadania.
- [ ] Przetestować uprawnienia katalogów na hostingu.
- [ ] Włączyć logowanie błędów.

## Notatka na powrót do tematu

Kierunek, do którego wracamy:

```text
Nowa aplikacja pod zwykły hosting WordPress:
frontend w podfolderze + PHP MVC API + MySQL jako kolejka/status + cron worker + OpenAI gpt-image-2.
```

Najważniejsza decyzja na następny krok:

```text
Budujemy jako osobną aplikację PHP w /app/ uruchamianą w podfolderze hostingu WordPress.
```

## Aktualizacja po feedbacku zespołu

Feedback wskazuje, że aplikacja nie powinna być tylko generatorem ładnych teł produktowych. Lepszy kierunek produktowy:

```text
generator gotowych kreacji produktowo-reklamowych pod performance
```

Wnioski:

- użytkownik powinien wybierać cel kreacji, np. CTR, sprzedaż, rozpoznawalność, promocja;
- potrzebne są presety stylów i scenerii, a nie tylko wolne pole tekstowe;
- kreacje dla wielu produktów powinny mieć opcję spójnej serii;
- tekst reklamowy powinien być częścią briefu: nagłówek, benefit, CTA, promocja;
- placementy reklamowe powinny być jawne: Meta Feed, Meta Story, Google Display, format kwadratowy;
- XML powinien w przyszłości najpierw pokazać listę produktów do wyboru, zamiast automatycznie wybierać pierwsze produkty;
- status powinien być widoczny per produkt i per wariant;
- trzeba kontrolować liczbę wariantów, czas i koszt.

Decyzja:

```text
OpenAI/gpt-image-2 traktujemy jako główny silnik generowania kreacji z tekstem reklamowym.
```

Konsekwencja techniczna:

- frontend zbiera `creativeBrief`;
- PHP trzyma klucz OpenAI;
- backend wysyła do OpenAI produkt, obrazy, cel, placement, copy i ustawienia wariantów;
- frontend nigdy nie komunikuje się z OpenAI bezpośrednio.

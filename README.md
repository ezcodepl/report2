# Raporty 2.0 - dashboard SOC Logsign z MySQL

Raporty 2.0 to kontenerowa aplikacja PHP/Nginx/MySQL do importowania raportów HTML z systemu Logsign, ich archiwizacji, automatycznego pobierania ze skrzynek pocztowych (IMAP + Webmail 2FA/TOTP) oraz zapisu znormalizowanych danych do bazy MySQL. Warstwa wizualna dashboardów raportów została zachowana w stylu wersji 1.x, natomiast statystyki zostały rozbudowane o odczyt z MySQL, dodatkowe zestawienia TOP oraz przyciski **Pokaż pozostałe** przy tabelach.

## Najważniejsze zmiany w wersji 2.0

- zapis importowanych raportów do MySQL,
- automatyczne pobieranie raportów ze skrzynek pocztowych przez IMAP oraz harmonogram `src/cron_fetch.php`,
- obsługa uwierzytelniania 2FA/MFA, generatora kodów czasowych TOTP (Base32) oraz mechanizm odblokowania publicznego IP serwera przez Webmail (Roundcube) z wskaźnikiem statusu na górnym pasku,
- strumieniowy podgląd postępu pobierania wiadomości na żywo (NDJSON) przez `src/mail_api.php`,
- zachowanie plików HTML w katalogu `src/dane/YYYY-MM-DD/` jako archiwum (w tym obsługa zagnieżdżonych archiwów ZIP-w-ZIP),
- konfiguracja połączenia z bazą przez plik `.env`,
- automatyczne tworzenie schematu bazy przy starcie/importach,
- rozbudowany panel `stats.php` oparty o MySQL,
- tabele TOP z przyciskiem **Pokaż pozostałe**,
- port aplikacji ustawiony na `8094:80`,
- port MySQL ustawiony na `3309:3306`,
- kontenery nazwane prefiksem `raport2-*`.

## Architektura

```text
ZIP z raportami Logsign / Skrzynka IMAP (+ Webmail 2FA / cron_fetch.php)
        |
        v
src/upload.php / src/mail_api.php / src/cron_fetch.php
        |
        +-- zapis HTML do src/dane/YYYY-MM-DD/ (w tym zagnieżdżone ZIP)
        |
        +-- parser PHP według typu raportu
        |
        v
MySQL: reports + report_events + import_logs
        |
        +-- index.php: obecny widok raportów z archiwum HTML
        |
        +-- stats.php: nowe statystyki z MySQL
        |
        +-- settings.php: konfiguracja IMAP, 2FA/TOTP, harmonogram i status Webmail 2FA
```

Aplikacja działa w modelu hybrydowym: HTML-e zostają na dysku, natomiast dane analityczne trafiają do MySQL. Dzięki temu obecne widoki pozostają kompatybilne, a statystyki są szybsze i bardziej rozbudowane.

## Wymagania

- Docker,
- Docker Compose,
- wolne porty `8094` oraz `3309`.

## Uruchomienie

1. Rozpakuj lub sklonuj paczkę projektu.
2. Wejdź do katalogu projektu:

```bash
cd raporty-2.0
```

3. Uruchom kontenery:

```bash
docker compose up -d --build
```

4. Otwórz aplikację:

```text
http://localhost:8094
```

5. Panel statystyk MySQL:

```text
http://localhost:8094/stats.php
```

6. Panel ustawień IMAP, 2FA i harmonogramu:

```text
http://localhost:8094/settings.php
```

## Konfiguracja `.env`

Plik `.env` znajduje się w katalogu głównym projektu:

```env
APP_NAME=Raporty 2.0
APP_PORT=8094

MYSQL_HOST=db
MYSQL_PORT=3306
MYSQL_DATABASE=raporty_db
MYSQL_ROOT_PASSWORD=root_password
MYSQL_USER=raport_user
MYSQL_PASSWORD=raport_pass

MYSQL_EXTERNAL_PORT=3309
```

Ważne: aplikacja PHP łączy się z bazą po nazwie usługi Docker Compose, czyli `db:3306`. Narzędzia zewnętrzne, np. DBeaver, łączą się z hosta przez `127.0.0.1:3309`.

## Dane do DBeaver

```text
Host: 127.0.0.1
Port: 3309
Database: raporty_db
User: raport_user
Password: raport_pass
```

Dla sterownika MySQL 8 w DBeaver można dodać właściwości:

```text
allowPublicKeyRetrieval=true
useSSL=false
```

## Kontenery

Projekt używa następujących kontenerów:

```text
raport2-web    - Nginx, port aplikacji 8094
raport2-app    - PHP-FPM 8.4 z rozszerzeniami ZIP, cURL, OpenSSL, IMAP/Sockets oraz PDO MySQL
raport2-db     - MySQL 8.0, port zewnętrzny 3309
```

## Struktura projektu

```text
raporty-2.0/
├── .env
├── .gitignore
├── docker-compose.yml
├── Dockerfile
├── README.md
├── dokumentacja.pdf
├── nginx.conf
├── upload.ini
├── database/
│   └── schema.sql
└── src/
    ├── index.php
    ├── upload.php
    ├── stats.php
    ├── settings.php
    ├── mail_api.php
    ├── cron_fetch.php
    ├── config/
    │   └── database.php
    ├── db/
    │   ├── importer.php
    │   └── schema.sql
    ├── mail/
    │   ├── ImapFetcherService.php
    │   ├── TotpService.php
    │   ├── WebmailAuthService.php
    │   └── ZipReportProcessor.php
    ├── parsers/
    │   ├── parser.php
    │   ├── parser_host_logowanie.php
    │   ├── parser_odrzuconych_polaczen_wew.php
    │   ├── parser_odrzucownych_polaczen_zew.php
    │   ├── parser_polaczen_niestandardowe_porty.php
    │   ├── parser_skanowanie.php
    │   ├── parser_skanowanie_wew.php
    │   ├── parser_skanowanie_zew.php
    │   └── parser_uzytkownicy_bledne_logowanie.php
    ├── inc/
    │   ├── view_host_logowanie.php
    │   ├── view_niestandardowe_porty.php
    │   ├── view_polaczenia_host_wew.php
    │   ├── view_polaczenia_host_zew.php
    │   ├── view_skanowanie_port_host_wew.php
    │   ├── view_skanowanie_port_host_zew.php
    │   ├── view_transfer.php
    │   ├── view_uzytkownicy_logowanie.php
    │   └── webmail_modal_and_sync_ui.php
    ├── dane/
    │   └── archiwum raportów HTML (YYYY-MM-DD/)
    └── temp/
        └── katalog roboczy uploadu i rozpakowywania załączników
```

## Schemat bazy danych

### `reports`

Tabela przechowuje jeden rekord na każdy zaimportowany raport HTML.

Najważniejsze kolumny:

- `report_date` - data raportu,
- `report_type` - wykryty typ raportu,
- `original_filename` - nazwa oryginalna,
- `stored_filename` - nazwa po normalizacji,
- `file_path` - ścieżka do pliku HTML,
- `checksum` - SHA-256 do wykrywania duplikatów,
- `events_total` - suma zdarzeń,
- `parser_status` - status parsowania.

### `report_events`

Tabela przechowuje znormalizowane zdarzenia lub agregaty odczytane z parserów.

Obsługiwane pola obejmują m.in.:

- `source_ip`,
- `source_host`,
- `source_user`,
- `source_country`,
- `destination_ip`,
- `destination_port`,
- `destination_country`,
- `protocol_name`,
- `service_name`,
- `application_name`,
- `application_category`,
- `event_subtype`,
- `bytes_rx`, `bytes_tx`, `bytes_total`,
- `raw_payload` z oryginalnym wynikiem parsera w JSON.

### `import_logs`

Tabela pomocnicza na logi importów i błędów (zarówno z ręcznego uploadu, jak i pobierania IMAP).

## Obsługiwane raporty

Aplikacja zachowuje obsługę parserów z wersji 1.x:

- transfer hostów (`parser.php`),
- hosty wewnętrzne skanujące porty (`parser_skanowanie_wew.php`),
- hosty zewnętrzne skanujące porty (`parser_skanowanie_zew.php`),
- błędne logowania według hostów (`parser_host_logowanie.php`),
- błędne logowania według użytkowników (`parser_uzytkownicy_bledne_logowanie.php`),
- odrzucone połączenia z hostów wewnętrznych (`parser_odrzuconych_polaczen_wew.php`),
- odrzucone połączenia z hostów zewnętrznych (`parser_odrzucownych_polaczen_zew.php`),
- połączenia wychodzące na niestandardowe porty (`parser_polaczen_niestandardowe_porty.php`).

## Przepływ importu

1. Użytkownik wgrywa ZIP przez dashboard (`upload.php`) lub uruchamia pobieranie ze skrzynki IMAP (`mail_api.php` / `cron_fetch.php`).
2. `upload.php` lub `ZipReportProcessor.php` rozpakowuje paczkę, również archiwa zagnieżdżone (ZIP-w-ZIP).
3. Pliki HTML trafiają do `src/dane/YYYY-MM-DD/`.
4. Importer wylicza checksum SHA-256.
5. Jeżeli raport nie istnieje w bazie, tworzony jest rekord w `reports`.
6. Wykrywany jest typ raportu.
7. Uruchamiany jest odpowiedni parser.
8. Wynik parsera jest zapisywany do `report_events`.
9. Panel statystyk i widoki dashboardu korzystają z zapisanych danych.

## Statystyki 2.0

Nowy panel `stats.php` pokazuje:

- liczbę raportów,
- sumę zdarzeń,
- liczbę unikalnych IP źródłowych,
- liczbę hostów,
- łączny transfer,
- trend dzienny zdarzeń,
- TOP typów raportów,
- TOP Source.IP,
- TOP Source.HostName,
- TOP Source.UserName,
- TOP Source.Country,
- TOP Destination.IP,
- TOP Destination.Port,
- TOP Destination.Country,
- TOP Protocol.Name,
- TOP Service.Name,
- TOP Application.Name,
- TOP Application.Category,
- TOP EventMap.SubType,
- TOP godzin,
- TOP transferu.

Przy tabelach z większą liczbą wyników dostępny jest przycisk **Pokaż pozostałe**.

## Moduł Ustawienia, Pobieranie poczty IMAP oraz Webmail 2FA

- **Zakładka `Ustawienia` (`src/settings.php`)**:
  - Konfiguracja kont pocztowych IMAP (host, port, szyfrowanie SSL/STARTTLS, folder `INBOX`, filtr nieprzeczytanych wiadomości `UNSEEN` oraz oznaczanie przetworzonych wiadomości flagą `\Seen`).
  - Konfiguracja połączenia z Webmailem oraz parametrów uwierzytelniania wieloskładnikowego **MFA / 2FA**.
- **Autoryzacja Webmail 2FA (`src/mail/WebmailAuthService.php`, `src/inc/webmail_modal_and_sync_ui.php`)**:
  - **Webmail 2FA (Roundcube)** — przycisk na górnym pasku aplikacji (`Dashboard`, `Statystyki`, `Ustawienia`) otwiera 3-etapowe okno logowania do Webmaila, odblokowując publiczny adres IP serwera dla połączeń IMAP na 24 godziny.
  - **Wskaźnik statusu na górnym pasku**: przycisk **Webmail 2FA** świeci na **szklany zielony**, gdy autoryzacja jest aktywna (`< 24h` dla bieżącego publicznego IP serwera), a po upływie 24 godzin lub zmianie adresu IP zmienia kolor na **czerwony**.
  - **Automatyczny generator TOTP (`src/mail/TotpService.php`)**: generowanie kodów czasowych TOTP na podstawie sekretu Base32 oraz obsługa jednorazowego kodu ważnego przez 24 godziny.
- **Pobieranie poczty i przetwarzanie załączników (`src/mail/ImapFetcherService.php`, `src/mail/ZipReportProcessor.php`, `src/mail_api.php`)**:
  - **Przycisk `Pobierz wiadomości`** na górnym pasku uruchamia natychmiastowe pobieranie z paskiem postępu na żywo w formacie strumieniowym (`NDJSON`).
  - Obsługa wieloczęściowych wiadomości MIME, dekodowania nagłówków RFC 2231/2047 oraz rekurencyjnego rozpakowywania załączników `.zip` (w tym zagnieżdżonych ZIP-w-ZIP) i bezpośrednich załączników `.html`.
- **Harmonogram automatycznego pobierania (`src/cron_fetch.php`)**:
  - Cykliczne sprawdzanie skonfigurowanych skrzynek w kontenerze `raport2-app`, automatyczne rozpakowywanie załączników, zapisywanie raportów HTML w `src/dane/RRRR-MM-DD/` oraz importowanie ich do bazy MySQL.

## Komendy administracyjne

Status kontenerów:

```bash
docker compose ps
```

Logi aplikacji:

```bash
docker compose logs app
```

Logi bazy:

```bash
docker compose logs db
```

Ręczne uruchomienie pobierania wiadomości z IMAP w kontenerze:

```bash
docker exec raport2-app php /var/www/html/cron_fetch.php
```

Sprawdzenie konfiguracji certyfikatów CA w PHP/cURL:

```bash
docker exec raport2-app php -i | grep -E "curl.cainfo|openssl.cafile"
```

Aktualizacja bundla certyfikatów CA (np. dla pośrednich certyfikatów cyber_Folks / Certum) w kontenerze `raport2-app`:

```bash
docker exec -u 0 raport2-app sh -c '
if command -v apk >/dev/null 2>&1; then
  apk add --no-cache ca-certificates && update-ca-certificates
elif command -v apt-get >/dev/null 2>&1; then
  apt-get update && apt-get install -y --no-install-recommends ca-certificates && update-ca-certificates
fi
' && docker restart raport2-app
```

Wejście do MySQL z kontenera:

```bash
docker exec -it raport2-db mysql -uraport_user -praport_pass raporty_db
```

Test tabel:

```sql
SHOW TABLES;
SELECT COUNT(*) FROM reports;
SELECT COUNT(*) FROM report_events;
```

Zatrzymanie:

```bash
docker compose down
```

Zatrzymanie z usunięciem danych bazy:

```bash
docker compose down -v
```

## Bezpieczeństwo

- Produkcyjnie należy zmienić hasła w `.env` oraz nie wypychać wrażliwych haseł ani sekretów TOTP do publicznego repozytorium Git.
- Katalog `src/dane/` zawiera importowane raporty i może zawierać dane wrażliwe.
- Katalog `src/temp/` jest roboczy i powinien być czyszczony po imporcie.
- W środowisku produkcyjnym warto dodać autoryzację użytkowników, HTTPS oraz ograniczenie dostępu do panelu.
- W przypadku serwerów pocztowych korzystających z certyfikatów pośrednich (np. cyber_Folks / Certum) kontener `raport2-app` wymaga aktualnego magazynu `ca-certificates` oraz jawnego wskazania `openssl.cafile` i `curl.cainfo` w konfiguracji PHP.

## Uwagi developerskie

- Obecne widoki dashboardów w `src/inc/` zostały zachowane wizualnie.
- `index.php` nadal potrafi czytać raporty z archiwum HTML.
- `stats.php` jest oparty o MySQL.
- Importer nie blokuje archiwizacji pliku, gdy zapis do MySQL zwróci błąd - błąd trafia do logów.
- Duplikaty raportów są wykrywane po checksum SHA-256.

## Szybki scenariusz testowy

1. Uruchom projekt:

```bash
docker compose up -d --build
```

2. Wejdź na:

```text
http://localhost:8094
```

3. Wgraj ZIP z raportami HTML lub skonfiguruj IMAP oraz Webmail 2FA w `http://localhost:8094/settings.php` i użyj przycisku **Pobierz wiadomości**.
4. Otwórz:

```text
http://localhost:8094/stats.php
```

5. Sprawdź w MySQL:

```bash
docker exec -it raport2-db mysql -uraport_user -praport_pass raporty_db -e "SELECT COUNT(*) FROM reports; SELECT COUNT(*) FROM report_events;"
```

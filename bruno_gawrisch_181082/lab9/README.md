# Dokumentacja projektu – Lab 9: Jakość i czytelność kodu CMS (v1.8)

## 1. Instrukcja uruchomienia i konfiguracji

Projekt obejmuje sklep rowerowy z systemem CMS, katalogiem sesyjnym ("lab4.php"), formularzem kontaktowym, resetem hasła administratora oraz wspólną wysyłką przez SMTP (PHPMailer + Mailpit) i oczyszczaniem HTML (HTML Purifier) w środowisku XAMPP ("pdo_mysql", "mbstring", PHP 8.2+).

1. Skopiuj lub sklonuj katalog lab9 do htdocs (domyślnie C:\xampp\htdocs\lab9), uruchom moduły **Apache** oraz **MySQL** w XAMPP i zaimportuj w **phpMyAdmin** do bazy "moja_strona_lab9" pliki "sql/schema.sql", "sql/seed.sql" oraz "sql/08_admin.sql".

2. W katalogu lab9 zainstaluj zależności PHP poleceniem "composer install" (wymagane pakiety to "phpmailer/phpmailer" oraz "ezyang/htmlpurifier"; w razie braku "ezyang/htmlpurifier" w "composer.json" doinstaluj go przez "composer require ezyang/htmlpurifier", a plik "vendor/jquery-4.0.0.min.js" pozostaje w repozytorium).

3. Nadaj kontom bazodanowym najmniejsze wymagane uprawnienia na bazie "moja_strona_lab9" ("SELECT" dla "cms_reader" na "page_list", "SELECT, INSERT, UPDATE, DELETE" dla "cmsAdmin" na "page_list" oraz "SELECT, UPDATE" dla "cms_auth" na "admin_accounts").

4. Wygeneruj lokalnie skrót hasła przez "password_hash(..., PASSWORD_DEFAULT)" i dodaj konto administratora do tabeli "admin_accounts" (z fikcyjnym adresem e-mail i "session_version = 1").

5. Utwórz lokalne pliki konfiguracyjne (w UTF-8 bez BOM) na podstawie szablonów "*.example.php": "cfg.php", "admin/cfg_admin.php", "cfg_auth.php" oraz "cfg_mail.php" (z SMTP na "127.0.0.1:1025", fikcyjnymi adresami np. "kontakt@sklep.test" oraz "base_url" wskazującym "http://localhost/lab9"), upewniając się, że pliki lokalne są w ".gitignore".

6. Uruchom lokalny serwer testowy Mailpit poleceniem "mailpit --smtp 127.0.0.1:1025 --listen 127.0.0.1:8025" i otwórz skrzynkę pod adresem "http://127.0.0.1:8025".

7. Otwórz w przeglądarce "http://localhost/lab9/index.php", "http://localhost/lab9/index.php?idp=filmy", "http://localhost/lab9/index.php?idp=kontakt", "http://localhost/lab9/lab4.php", "http://localhost/lab9/status.php", "http://localhost/lab9/admin/admin.php" oraz "http://localhost/lab9/reset_hasla.php".

## 2. Logika działania

**Refaktoryzacja i struktura modułów**

1. Stan wyjściowy ("v1.7") z 5 próbami zapisano w pierwszym commicie, wykryte błędy poprawiono w osobnym commicie (poprawka błędnego HTML w "includes/naglowek.php" i "index.php", ujednolicenie limitu długości aliasu do 20 znaków w "admin/admin.php", aktualizacja adresów i nazw baz w szablonach i skryptach SQL oraz odnotowanie braku wpisu "ezyang/htmlpurifier" w wyjściowym "composer.json"), a kolejne commity uporządkowały styl PHP-FIG, wydzieliły walidację w "contact.php" ("WalidujFormularzKontaktu()", "WalidujAdresEmail()") i "admin/admin.php" ("SprawdzSesjeAdministratora()", "WalidujIdPodstrony()", "WalidujDanePodstrony()"), przeniosły obsługę sesji i CSRF do "includes/session.php" oraz dodały komentarze PHPDoc.

2. Aplikacja rozdziela trzy połączenia PDO: "$pdo" ("cfg.php", "cms_reader") tylko do odczytu opublikowanych podstron i menu, "$pdoAdmin" ("admin/cfg_admin.php", "cmsAdmin") do CRUD na "page_list" oraz "$pdoAuth" ("cfg_auth.php", "cms_auth") wyłącznie do "SELECT" i "UPDATE" na "admin_accounts".

3. W analizie zapytań SQL: odczyt po aliasie ze statusem "1" i "LIMIT 1" w "showpage.php" zwraca najwyżej 1 wiersz i korzysta z unikalnego indeksu "alias" (w "EXPLAIN": "key = alias", "type = const", "rows = 1"); zapytanie menu bez "LIMIT" pobiera wszystkie opublikowane strony według "id"; zapytania "UPDATE" i "DELETE" w "admin/admin.php" ograniczają zmianę do jednego rekordu po kluczu głównym "WHERE id = :id".

**Kluczowe przepływy żądań (odczyt strony, zapis edycji, kontakt, reset hasła)**

1. **Odczyt podstrony ("GET index.php?idp=<alias>"):** waliduje "idp" wyrażeniem "/^[a-z0-9-]{1,20}$/" (domyślnie "glowna"), dołącza pliki ze stałych ścieżek ("__DIR__"), pobiera menu ("status = 1") oraz wywołuje "PokazPodstrone()" – zwraca "200" (z "htmlspecialchars()" na tytułach i linkach), "404" dla niepoprawnego lub nieopublikowanego aliasu albo "500" przy błędzie bazy.

2. **Zapis edycji w CMS ("POST admin/admin.php", "akcja=zapisz_edycje"):** sprawdza token CSRF ("403"), sesję i "session_version" w "admin_accounts" przez "SprawdzSesjeAdministratora()" ("403"), "WalidujIdPodstrony()" ("400") oraz "WalidujDanePodstrony()" z HTML Purifier ("400" lub "500"), sprawdza istnienie rekordu ("404"), wykonuje "UPDATE" po ":id" i przekierowuje kodem "303".

3. **Formularz kontaktowy ("POST index.php?idp=kontakt"):** sprawdza CSRF ("403"), waliduje pola przez "WalidujFormularzKontaktu()" ("400", z ponownym wyświetleniem zakodowanym przez "htmlspecialchars()") oraz limit 30 s w sesji ("429"), wysyła wiadomość tekstową UTF-8 przez "WyslijMailSmtp()" (z "From", "To" i stałym tematem z "cfg_mail.php" oraz adresem klienta wyłącznie w "Reply-To"), po czym zwraca "303" (bez ponownego wysyłania po odświeżeniu) lub "503" przy awarii SMTP.

4. **Ustawienie nowego hasła ("GET" i "POST reset_hasla.php"):** wejście "GET" z 64-znakowym kodem szesnastkowym ustawia nagłówki "Cache-Control: no-store" oraz "Referrer-Policy: no-referrer", sprawdza ważność tokenu ("reset_expires_at > UTC_TIMESTAMP()") bez jego zużywania ("400" przy błędnym lub wygasłym); "POST" (bez tokenu w URL) sprawdza CSRF ("403"), token, zgodność i długość hasła 12–72 znaki/bajty ("400") i wykonuje jeden "UPDATE" ustawiający nowy skrót hasła, czyszczący pola resetu do NULL i zwiększający "session_version" o 1 ("303" przy "rowCount() === 1", unieważniając stare sesje panelu przy zachowaniu wyboru w "lab4.php", a "400" gdy link jest niepoprawny, zużyty lub wygasły).

## 3. Raport z testów aplikacji

**Porównanie prób 1–5 przed ("v1.7") i po ("v1.8") zmianach oraz próba 6:**
- **Próba 1 (Widoki i katalog):** przed i po zmianach strony główne, "filmy", "style.css" oraz "status.php" zwróciły "200", nieznany alias i "szkic-test" zwróciły "404", a filtrowanie i wybór produktu w "lab4.php" działały poprawnie ("303" -> "200"); w "v1.8" poprawiono ponadto strukturę HTML w "includes/naglowek.php".
- **Próba 2 (Edycja i dostęp do CMS):** przed i po zmianach logowanie i zapis podstrony zwracały "303", szkic był ukryty ("404") aż do publikacji ("200"), a po wylogowaniu wejście na adres edycji blokowało dostęp do formularza (w "v1.8" realizowane przez "SprawdzSesjeAdministratora()").
- **Próba 3 (Kontakt i poczta):** przed i po zmianach poprawny "POST" dawał "303" i jedną wiadomość w Mailpit, odświeżenie nie wysyłało ponownie, a po wyłączeniu Mailpit i odczekaniu 30 s "POST" zwracał "503".
- **Próba 4 (Reset hasła i sesja):** przed i po zmianach dwukrotny "GET" linku dawał "200" bez zużycia kodu, zmiana hasła dawała "303", ponowny "GET" zużytego linku dawał "400", nowe hasło działało, a inna sesja traciła dostęp do panelu przy zachowaniu wyboru z "lab4.php".
- **Próba 5 (Błąd danych przy edycji):** przed i po zmianach wejście na "GET admin/admin.php?akcja=edytuj&id=0" zwracało "400" bez zmian w "page_list".
- **Próba 6 (Start z czystej kopii):** po sklonowaniu "lab9", uruchomieniu "composer install", odtworzeniu bazy "moja_strona_lab9" i lokalnych plików konfiguracyjnych bez UTF-8 BOM wykryto brak "ezyang/htmlpurifier" w "composer.json" (z powodu uprawnień lokalnego pliku z "lab8"); po doinstalowaniu pakietu wszystkie próby 1–5 przeszły na czystej kopii.

## 4. Zdiagnozowane problemy

**Problem 1: Przedwczesne zamknięcie HTML i błędny atrybut w "includes/naglowek.php"**
Nagłówek zawierał zbędne znaczniki zamykające, "lang="en"" oraz przycisk wewnątrz odnośnika.
*Rozwiązanie:* Usunięto nadmiarowe znaczniki zamykające, ustawiono "lang="pl"" i poprawiono strukturę przycisku motywu.

**Problem 2: Zbyt szeroki limit długości aliasu w formularzu i walidacji "admin/admin.php"**
Walidacja przy dodawaniu podstrony pozwalała na 100 znaków zamiast zgodnego z bazą i "index.php" limitu 20 znaków.
*Rozwiązanie:* Ujednolicono maksymalną długość aliasu do 20 znaków w walidacji PHP oraz atrybucie "maxlength" formularza.

**Problem 3: Brak "ezyang/htmlpurifier" w sklonowanym "composer.json" z "lab8"**
W pliku "composer.json" po migracji z "lab8" figurował tylko "phpmailer/phpmailer".
*Rozwiązanie:* Doinstalowano "ezyang/htmlpurifier" przez Composer i opisano ten krok w instrukcji uruchomienia.

**Problem 4: Ryzyko UTF-8 BOM w lokalnych plikach konfiguracyjnych**
Znak BOM przed "<?php" w plikach konfiguracyjnych może zakłócić nagłówki przekierowań "303".
*Rozwiązanie:* Zapisano lokalne pliki konfiguracyjne w kodowaniu UTF-8 bez BOM i wskazano ten wymóg w instrukcji.

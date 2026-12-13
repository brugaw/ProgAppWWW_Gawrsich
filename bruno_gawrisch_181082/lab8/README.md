# Dokumentacja projektu – Lab 8: Kontakt i reset hasła w CMS (v1.7)

## 1. Instrukcja uruchomienia i konfiguracji

Projekt wykorzystuje serwer Apache, bazę danych MySQL (MariaDB) w środowisku XAMPP z rozszerzeniem PDO ("pdo_mysql"), bibliotekę PHPMailer do wysyłki wiadomości przez SMTP oraz lokalny serwer testowy poczty Mailpit.

1. Skopiuj folder lab8 do katalogu htdocs (domyślnie C:\xampp\htdocs\lab8), uruchom moduły **Apache** oraz **MySQL** w XAMPP i zaimportuj w **phpMyAdmin** do bazy "moja_strona" pliki "sql/schema.sql", "sql/seed.sql" oraz "sql/08_admin.sql".

2. W katalogu lab8 zainstaluj zależności poleceniem "composer install" (wymagane paczki to "phpmailer/phpmailer" oraz "ezyang/htmlpurifier").

3. Uruchom lokalny serwer testowy Mailpit poleceniem "mailpit --smtp 127.0.0.1:1025 --listen 127.0.0.1:8025" i otwórz skrzynkę pod adresem "http://127.0.0.1:8025".

4. Skonfiguruj trzy oddzielne połączenia PDO z bazą "moja_strona" zgodnie z zasadą najmniejszych uprawnień:
   - "cfg.php" (z szablonu "cfg.example.php") – odczyt opublikowanych podstron i menu ("SELECT" na tabeli "page_list"),
   - "admin/cfg_admin.php" (z szablonu "admin/cfg_admin.example.php") – zarządzanie podstronami w panelu ("SELECT", "INSERT", "UPDATE", "DELETE" na tabeli "page_list"),
   - "cfg_auth.php" (z szablonu "cfg_auth.example.php") – logowanie do panelu i obsługa resetu hasła ("SELECT", "UPDATE" wyłącznie na tabeli "admin_accounts").

5. Skopiuj "cfg_mail.example.php" jako "cfg_mail.php", ustaw fikcyjne adresy testowe (np. "kontakt@sklep.test") oraz bazowy adres aplikacji, a w bazie dodaj konto administratora ze skrótem hasła wygenerowanym funkcją "password_hash()".

6. Upewnij się, że pliki lokalne ("cfg.php", "cfg_mail.php", "cfg_auth.php", "admin/cfg_admin.php") znajdują się w ".gitignore".

7. Otwórz w przeglądarce:
   - "http://localhost/lab8/index.php?idp=kontakt" – stronę z formularzem kontaktowym,
   - "http://localhost/lab8/admin/admin.php" – panel administracyjny CMS (wersja v1.7),
   - "http://localhost/lab8/reset_hasla.php" – formularz resetu hasła administratora.

## 2. Logika działania (pseudokod i przebieg)

**Formularz kontaktowy ("index.php", "contact.php", "cfg_mail.php")**

1. Przy wejściu na "index.php?idp=kontakt" aplikacja pobiera opublikowaną podstronę ("status = 1"), uruchamia bezpieczną sesję, generuje token CSRF i wyświetla formularz funkcją "PokazKontakt()".

2. Przy wysłaniu formularza metodą POST funkcja "WyslijMailKontakt()" sprawdza token CSRF ("403"), limit jednej poprawnej wysyłki na 30 sekund w sesji ("429") oraz poprawność pól: adres e-mail, temat od 3 do 120 znaków i treść od 10 do 2000 znaków ("400", z kodowaniem wartości przez "htmlspecialchars()").

3. Wspólna funkcja "WyslijMailSmtp()" wysyła wiadomość tekstową w UTF-8 przez PHPMailer do Mailpit. Nadawca i odbiorca pochodzą z "cfg_mail.php", adres klienta trafia wyłącznie do pola "Reply-To", temat klienta wpisywany jest w treść, a nagłówek wiadomości ma stały temat.

4. Po poprawnym wysłaniu zapisywany jest czas próby w sesji i następuje przekierowanie "303" na stronę potwierdzenia (odświeżenie nie wysyła wiadomości ponownie). Błąd połączenia SMTP zwraca kod "503" i ogólny komunikat.

**Logowanie i reset hasła ("admin/admin.php", "reset_hasla.php", "contact.php")**

1. Logowanie w "admin/admin.php" pobiera konto z tabeli "admin_accounts" po loginie, weryfikuje hasło przez "password_verify()", zmienia identyfikator sesji i zapisuje w sesji numer wersji dostępu. Przed każdym chronionym widokiem lub zapisem wersja ta jest porównywana z bazą – jej zmiana wylogowuje starą sesję panelu bez kasowania koszyka w "lab4.php".

2. Formularz w "reset_hasla.php" obsługiwany przez "PrzypomnijHaslo()" sprawdza CSRF ("403"), poprawność adresu e-mail ("400") oraz osobny limit 30 sekund w sesji ("429"). Po przejściu kontroli zawsze przekierowuje kodem "303" i wyświetla ten sam komunikat, niezależnie od tego, czy konto istnieje i czy poczta zadziałała.

3. Dla istniejącego konta losowany jest jednorazowy kod ("bin2hex(random_bytes(32))"), a w bazie zapisywany jest wyłącznie jego skrót SHA-256 i termin ważności 15 minut w UTC (zastępując poprzedni kod). Link do "reset_hasla.php" wysyłany jest na adres przypisany do konta, bez hasła w treści.

4. Wejście GET na "reset_hasla.php" z ważnym kodem wyświetla formularz nowego hasła bez zużywania linku (z nagłówkami "Cache-Control: no-store" oraz "Referrer-Policy: no-referrer"). Wysłanie nowego hasła (min. 12 zanków) metodą POST wykonuje jedno zapytanie "UPDATE", które zapisuje nowy skrót hasła, czyści pola resetu do NULL i zwiększa numer wersji sesji o 1, po czym przekierowuje kodem "303" do logowania. Niepoprawny, zużyty lub wygasły kod zwraca "400".

## 3. Raport z testów aplikacji

**Kontakt i odświeżenie:**
Wysłanie wiadomości z polskimi znakami przez formularz na "index.php?idp=kontakt" zwróciło kod "303" i przekierowało na GET "200". W Mailpit odebrano dokładnie jedną wiadomość w UTF-8 z poprawnymi nagłówkami nadawcy, odbiorcy, stałym tematem oraz adresem klienta w "Reply-To". Odświeżenie strony potwierdzenia nie wysłało drugiej wiadomości.

**Błędy formularza i awaria poczty:**
Błędny adres e-mail, puste pole oraz przesłanie pola jako tablicy zwróciły kod "400", brak tokenu CSRF zwrócił "403", a ponowna wysyłka przed upływem 30 sekund zwróciła "429". Po wyłączeniu Mailpit i odczekaniu limitu wysyłka zwróciła kod "503" z ogólnym komunikatem błędu.

**Prośba o link resetujący:**
Dla znanego i nieznanego adresu e-mail oraz przy wyłączonym Mailpit formularz zwrócił kod "303" i ten sam komunikat informujący o sprawdzeniu skrzynki. Mailpit odebrał wiadomość z linkiem wyłącznie dla istniejącego konta (bez hasła), w bazie zapisał się skrót SHA-256 i czas ważności +15 minut w UTC, a zbyt szybka ponowna próba zwróciła "429".

**Zmiana hasła i unieważnienie sesji:**
Dwukrotne otwarcie linku metodą GET zwróciło "200" i nie zużyło kodu. Hasła krótsze niż 12 znaków lub dłuższe niż 72 bajty zwróciły "400". Poprawna zmiana hasła przekierowała kodem "303" do logowania, wyczyściła pola resetu w bazie i zwiększyła wersję sesji – stare hasło przestało działać, nowe pozwoliło się zalogować, a poprzednia sesja utraciła dostęp do panelu CMS przy zachowaniu wyboru produktu w "lab4.php".

**Ważność linku resetującego:**
Ponowne użycie zużytego linku, użycie starego linku po wygenerowaniu nowego oraz użycie linku z terminem ważności cofniętym w bazie do czasu przeszłego zwróciły kod "400" i nie zmieniły hasła.

**Funkcje z poprzednich laboratoriów:**
Dodawanie i usuwanie podstron z czyszczeniem HTML przez HTML Purifier działa poprawnie, strona robocza "szkic-test" zwraca "404", a podstrony "filmy", katalog w "lab4.php" oraz zapytania AJAX zwracają "200". Konto z "cfg_auth.php" nie ma dostępu do tabeli "page_list" ani do usuwania rekordów w "admin_accounts".
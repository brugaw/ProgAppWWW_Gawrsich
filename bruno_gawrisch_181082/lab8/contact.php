<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

require_once __DIR__ . '/vendor/autoload.php';

function UruchomSesjeBezpiecznie(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => $isHttps,
    ]);
    session_start();
}

function PobierzKonfiguracjeMail(): array
{
    static $cfg = null;
    if (is_array($cfg)) {
        return $cfg;
    }

    $sciezka = __DIR__ . '/cfg_mail.php';
    if (!is_file($sciezka)) {
        throw new RuntimeException('Brak pliku konfiguracji poczty.');
    }

    $loaded = require $sciezka;
    if (!is_array($loaded)) {
        throw new RuntimeException('Niepoprawny format konfiguracji poczty.');
    }

    $cfg = $loaded;
    return $cfg;
}

function WyslijMailSmtp(
    string $doEmail,
    string $doNazwa,
    string $temat,
    string $trescTekstowa,
    ?string $replyToEmail = null,
    ?string $replyToNazwa = null
): bool {
    try {
        $cfg = PobierzKonfiguracjeMail();

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = (string) ($cfg['smtp_host'] ?? '127.0.0.1');
        $mail->Port = (int) ($cfg['smtp_port'] ?? 1025);
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_8BIT;
        $mail->isHTML(false);

        $auth = !empty($cfg['smtp_auth']);
        $mail->SMTPAuth = $auth;
        if ($auth) {
            $mail->Username = (string) ($cfg['smtp_username'] ?? '');
            $mail->Password = (string) ($cfg['smtp_password'] ?? '');
        }

        $encryption = (string) ($cfg['smtp_encryption'] ?? '');
        if ($encryption !== '') {
            $mail->SMTPSecure = $encryption;
        } else {
            $mail->SMTPAutoTLS = false;
        }

        $fromEmail = (string) ($cfg['from_email'] ?? 'kontakt@sklep.test');
        $fromName = (string) ($cfg['from_name'] ?? 'Sklep CMS');

        $mail->setFrom($fromEmail, $fromName);
        $mail->addAddress($doEmail, $doNazwa);

        if ($replyToEmail !== null && $replyToEmail !== '') {
            $mail->addReplyTo($replyToEmail, $replyToNazwa ?? '');
        }

        $mail->Subject = $temat;
        $mail->Body = $trescTekstowa;

        return $mail->send();
    } catch (MailerException $e) {
        error_log('Błąd wysyłki SMTP (PHPMailer): ' . $e->getMessage());
        return false;
    } catch (Throwable $e) {
        error_log('Nieoczekiwany błąd wysyłki SMTP: ' . $e->getMessage());
        return false;
    }
}

function ZapewnijTokenCsrf(string $kluczSesji): string
{
    UruchomSesjeBezpiecznie();
    if (!isset($_SESSION[$kluczSesji]) || !is_string($_SESSION[$kluczSesji]) || $_SESSION[$kluczSesji] === '') {
        $_SESSION[$kluczSesji] = bin2hex(random_bytes(32));
    }
    return $_SESSION[$kluczSesji];
}

function SprawdzTokenCsrf(string $kluczSesji, mixed $token): bool
{
    UruchomSesjeBezpiecznie();
    $oczekiwany = $_SESSION[$kluczSesji] ?? null;
    if (!is_string($oczekiwany) || $oczekiwany === '' || !is_string($token) || $token === '') {
        return false;
    }
    return hash_equals($oczekiwany, $token);
}

function SprawdzLimitSesji(string $kluczSesji, int $coIleSekund = 30): bool
{
    UruchomSesjeBezpiecznie();
    $teraz = time();
    $ostatnia = $_SESSION[$kluczSesji] ?? null;
    if (is_int($ostatnia) && ($teraz - $ostatnia) < $coIleSekund) {
        return false;
    }
    return true;
}

function OznaczUdanaProbeSesji(string $kluczSesji): void
{
    UruchomSesjeBezpiecznie();
    $_SESSION[$kluczSesji] = time();
}

function WyslijMailKontakt(): array
{
    UruchomSesjeBezpiecznie();

    $rawEmail = $_POST['email'] ?? null;
    $rawTemat = $_POST['temat'] ?? null;
    $rawTresc = $_POST['tresc'] ?? null;

    $dane = [
        'email' => is_string($rawEmail) ? trim($rawEmail) : '',
        'temat' => is_string($rawTemat) ? trim($rawTemat) : '',
        'tresc' => is_string($rawTresc) ? trim($rawTresc) : '',
    ];

    if (!SprawdzTokenCsrf('csrf_kontakt', $_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        return [
            'ok' => false,
            'blad' => 'Błąd 403: Nieprawidłowy token CSRF.',
            'dane' => $dane,
        ];
    }

    $email = $dane['email'];
    $temat = $dane['temat'];
    $tresc = $dane['tresc'];

    $emailOk = is_string($rawEmail)
        && $email !== ''
        && strlen($email) <= 254
        && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;

    $dlTemat = mb_strlen($temat, 'UTF-8');
    $tematOk = is_string($rawTemat) && $dlTemat >= 3 && $dlTemat <= 120;

    $dlTresc = mb_strlen($tresc, 'UTF-8');
    $trescOk = is_string($rawTresc) && $dlTresc >= 10 && $dlTresc <= 2000;

    if (!$emailOk || !$tematOk || !$trescOk) {
        http_response_code(400);
        return [
            'ok' => false,
            'blad' => 'Błąd 400: Sprawdź poprawność pól (poprawny e-mail, temat 3–120 znaków, treść 10–2000 znaków).',
            'dane' => $dane,
        ];
    }

    if (!SprawdzLimitSesji('last_kontakt_ok_ts', 30)) {
        http_response_code(429);
        return [
            'ok' => false,
            'blad' => 'Błąd 429: Odczekaj 30 sekund przed kolejną próbą wysłania wiadomości.',
            'dane' => $dane,
        ];
    }

    try {
        $cfg = PobierzKonfiguracjeMail();
    } catch (Throwable $e) {
        error_log('Błąd konfiguracji poczty (kontakt): ' . $e->getMessage());
        http_response_code(503);
        return [
            'ok' => false,
            'blad' => 'Błąd 503: Usługa pocztowa jest chwilowo niedostępna. Spróbuj ponownie później.',
            'dane' => $dane,
        ];
    }

    $doEmail = (string) ($cfg['contact_to_email'] ?? 'kontakt@sklep.test');
    $doNazwa = (string) ($cfg['contact_to_name'] ?? 'Obsługa sklepu');
    $stalyTemat = (string) ($cfg['contact_subject'] ?? 'Formularz kontaktowy');

    $trescWiadomosci = "Temat klienta: " . $temat . "\n"
        . "E-mail klienta: " . $email . "\n\n"
        . "Treść wiadomości:\n" . $tresc . "\n";

    $wyslano = WyslijMailSmtp($doEmail, $doNazwa, $stalyTemat, $trescWiadomosci, $email, '');
    if (!$wyslano) {
        http_response_code(503);
        return [
            'ok' => false,
            'blad' => 'Błąd 503: Usługa pocztowa jest chwilowo niedostępna. Spróbuj ponownie później.',
            'dane' => $dane,
        ];
    }

    OznaczUdanaProbeSesji('last_kontakt_ok_ts');
    header('Location: index.php?idp=kontakt&wyslano=1', true, 303);
    exit;
}

function PokazKontakt(string $blad = '', array $dane = [], bool $wyslano = false): void
{
    $token = ZapewnijTokenCsrf('csrf_kontakt');
    $esc = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $email = (string) ($dane['email'] ?? '');
    $temat = (string) ($dane['temat'] ?? '');
    $tresc = (string) ($dane['tresc'] ?? '');
    ?>
    <section class="karta kontakt-sekcja">
        <h2>Formularz kontaktowy</h2>
        <?php if ($wyslano): ?>
            <p role="status">Wiadomość została wysłana.</p>
        <?php endif; ?>
        <?php if ($blad !== ''): ?>
            <p role="alert"><?= $esc($blad) ?></p>
        <?php endif; ?>
        <form method="post" action="index.php?idp=kontakt" class="formularz-cms formularz-kontakt">
            <input type="hidden" name="csrf_token" value="<?= $esc($token) ?>">

            <label for="kontakt-email">Adres e-mail</label>
            <input type="email" id="kontakt-email" name="email" value="<?= $esc($email) ?>" maxlength="254" required>

            <label for="kontakt-temat">Temat</label>
            <input type="text" id="kontakt-temat" name="temat" value="<?= $esc($temat) ?>" minlength="3" maxlength="120" required>

            <label for="kontakt-tresc">Treść wiadomości</label>
            <textarea id="kontakt-tresc" name="tresc" rows="6" minlength="10" maxlength="2000" required><?= $esc($tresc) ?></textarea>

            <button type="submit">Wyślij wiadomość</button>
        </form>
    </section>
    <?php
}

function PrzypomnijHaslo(PDO $pdoAuth): array
{
    UruchomSesjeBezpiecznie();

    $rawEmail = $_POST['email'] ?? null;
    $email = is_string($rawEmail) ? trim($rawEmail) : '';

    if (!SprawdzTokenCsrf('csrf_reset', $_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        return [
            'ok' => false,
            'blad' => 'Błąd 403: Nieprawidłowy token CSRF.',
            'email' => $email,
        ];
    }

    $emailOk = is_string($rawEmail)
        && $email !== ''
        && strlen($email) <= 254
        && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;

    if (!$emailOk) {
        http_response_code(400);
        return [
            'ok' => false,
            'blad' => 'Błąd 400: Podaj poprawny adres e-mail.',
            'email' => $email,
        ];
    }

    if (!SprawdzLimitSesji('last_reset_ok_ts', 30)) {
        http_response_code(429);
        return [
            'ok' => false,
            'blad' => 'Błąd 429: Odczekaj 30 sekund przed kolejną prośbą o link resetujący.',
            'email' => $email,
        ];
    }

    OznaczUdanaProbeSesji('last_reset_ok_ts');

    try {
        $stmt = $pdoAuth->prepare('SELECT id, email FROM admin_accounts WHERE email = :email LIMIT 1');
        $stmt->execute([':email' => $email]);
        $konto = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($konto !== false) {
            $kod = bin2hex(random_bytes(32));
            $kodHash = hash('sha256', $kod);

            $updStmt = $pdoAuth->prepare(
                'UPDATE admin_accounts
                 SET reset_token_hash = :token_hash,
                     reset_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)
                 WHERE id = :id'
            );
            $updStmt->execute([
                ':token_hash' => $kodHash,
                ':id' => (int) $konto['id'],
            ]);

            $cfg = PobierzKonfiguracjeMail();
            $baseUrl = rtrim((string) ($cfg['base_url'] ?? 'http://localhost/lab8'), '/');
            $link = $baseUrl . '/reset_hasla.php?token=' . $kod;

            $trescWiadomosci = "Otrzymaliśmy prośbę o ustawienie nowego hasła do panelu CMS.\n\n"
                . "Aby ustawić nowe hasło, otwórz poniższy jednorazowy link (ważny przez 15 minut):\n"
                . $link . "\n\n"
                . "Jeśli to nie Ty wysłałeś prośbę, zignoruj tę wiadomość.\n";

            WyslijMailSmtp(
                (string) $konto['email'],
                'Administrator CMS',
                'Reset hasła do panelu CMS',
                $trescWiadomosci
            );
        }
    } catch (Throwable $e) {
        error_log('Błąd obsługi prośby o reset hasła: ' . $e->getMessage());
    }

    header('Location: reset_hasla.php?wyslano=1', true, 303);
    exit;
}

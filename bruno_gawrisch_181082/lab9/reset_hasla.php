<?php
declare(strict_types=1);

require_once __DIR__ . '/cfg_auth.php';
require_once __DIR__ . '/contact.php';

UruchomSesjeBezpiecznie();

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

$tryb = 'prosba';
$blad = '';
$komunikat = '';
$emailWartosc = '';
$tokenFormularza = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $rawAkcja = $_POST['akcja'] ?? 'prosba';
    $akcja = is_string($rawAkcja) ? $rawAkcja : '';

    if ($akcja === 'prosba') {
        $wynik = PrzypomnijHaslo($pdoAuth);
        $blad = (string) ($wynik['blad'] ?? '');
        $emailWartosc = (string) ($wynik['email'] ?? '');
        $tryb = 'prosba';
    } elseif ($akcja === 'ustaw_haslo') {
        if (!SprawdzTokenCsrf('csrf_reset', $_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            $blad = 'Błąd 403: Nieprawidłowy token CSRF.';
            $tryb = 'blad_linku';
        } else {
            $rawToken = $_POST['token'] ?? null;
            $rawHaslo = $_POST['haslo'] ?? null;
            $rawHasloPowtorz = $_POST['haslo_powtorz'] ?? null;

            $tokenOk = is_string($rawToken) && preg_match('/^[0-9a-f]{64}$/', $rawToken) === 1;

            if (!$tokenOk) {
                http_response_code(400);
                $blad = 'Błąd 400: Link resetowania hasła jest nieprawidłowy, zużyty lub wygasł.';
                $tryb = 'blad_linku';
            } elseif (
                !is_string($rawHaslo)
                || !is_string($rawHasloPowtorz)
                || $rawHaslo !== $rawHasloPowtorz
                || mb_strlen($rawHaslo, 'UTF-8') < 12
                || strlen($rawHaslo) > 72
            ) {
                http_response_code(400);
                $blad = 'Błąd 400: Hasła muszą być zgodne i mieć co najmniej 12 znaków oraz najwyżej 72 bajty.';
                $tryb = 'nowe_haslo';
                $tokenFormularza = $rawToken;
            } else {
                try {
                    $tokenHash = hash('sha256', $rawToken);
                    $nowyHash = password_hash($rawHaslo, PASSWORD_DEFAULT);

                    $updStmt = $pdoAuth->prepare(
                        'UPDATE admin_accounts
                         SET password_hash = :password_hash,
                             reset_token_hash = NULL,
                             reset_expires_at = NULL,
                             session_version = session_version + 1
                         WHERE reset_token_hash = :token_hash
                           AND reset_expires_at > UTC_TIMESTAMP()'
                    );
                    $updStmt->execute([
                        ':password_hash' => $nowyHash,
                        ':token_hash' => $tokenHash,
                    ]);

                    if ($updStmt->rowCount() === 1) {
                        $_SESSION['csrf_reset'] = bin2hex(random_bytes(32));
                        header('Location: admin/admin.php?sukces=haslo_zmienione', true, 303);
                        exit;
                    }

                    http_response_code(400);
                    $blad = 'Błąd 400: Link resetowania hasła jest nieprawidłowy, zużyty lub wygasł.';
                    $tryb = 'blad_linku';
                } catch (Throwable $e) {
                    error_log('Błąd zmiany hasła administratora: ' . $e->getMessage());
                    http_response_code(500);
                    $blad = 'Błąd 500: Wewnętrzny błąd serwera podczas zmiany hasła.';
                    $tryb = 'blad_linku';
                }
            }
        }
    } else {
        http_response_code(400);
        $blad = 'Błąd 400: Nieprawidłowa akcja formularza.';
        $tryb = 'prosba';
    }
} else {
    ZapewnijTokenCsrf('csrf_reset');

    if (array_key_exists('token', $_GET)) {
        $rawToken = $_GET['token'];
        $tokenOk = is_string($rawToken) && preg_match('/^[0-9a-f]{64}$/', $rawToken) === 1;

        if (!$tokenOk) {
            http_response_code(400);
            $blad = 'Błąd 400: Link resetowania hasła jest nieprawidłowy, zużyty lub wygasł.';
            $tryb = 'blad_linku';
        } else {
            try {
                $tokenHash = hash('sha256', $rawToken);
                $stmt = $pdoAuth->prepare(
                    'SELECT id
                     FROM admin_accounts
                     WHERE reset_token_hash = :token_hash
                       AND reset_expires_at > UTC_TIMESTAMP()
                     LIMIT 1'
                );
                $stmt->execute([':token_hash' => $tokenHash]);

                if ($stmt->fetch(PDO::FETCH_ASSOC) !== false) {
                    $tryb = 'nowe_haslo';
                    $tokenFormularza = $rawToken;
                } else {
                    http_response_code(400);
                    $blad = 'Błąd 400: Link resetowania hasła jest nieprawidłowy, zużyty lub wygasł.';
                    $tryb = 'blad_linku';
                }
            } catch (Throwable $e) {
                error_log('Błąd sprawdzania tokenu resetu hasła: ' . $e->getMessage());
                http_response_code(500);
                $blad = 'Błąd 500: Wewnętrzny błąd serwera.';
                $tryb = 'blad_linku';
            }
        }
    } elseif (is_string($_GET['wyslano'] ?? null) && $_GET['wyslano'] === '1') {
        $komunikat = 'Jeśli adres należy do konta, sprawdź skrzynkę';
        $tryb = 'prosba';
    }
}

$csrfReset = ZapewnijTokenCsrf('csrf_reset');
$esc = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset hasła - Panel CMS</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
    <header>
        <h1>Reset hasła do panelu CMS</h1>
        <nav aria-label="Nawigacja">
            <a href="index.php?idp=glowna">Strona główna</a>
            <a href="admin/admin.php">Logowanie do panelu</a>
        </nav>
    </header>

    <main>
        <section class="karta">
            <?php if ($tryb === 'nowe_haslo'): ?>
                <h2>Ustaw nowe hasło</h2>
                <?php if ($blad !== ''): ?>
                    <p role="alert"><?= $esc($blad) ?></p>
                <?php endif; ?>
                <form method="post" action="reset_hasla.php" class="formularz-cms">
                    <input type="hidden" name="csrf_token" value="<?= $esc($csrfReset) ?>">
                    <input type="hidden" name="akcja" value="ustaw_haslo">
                    <input type="hidden" name="token" value="<?= $esc($tokenFormularza) ?>">

                    <label for="haslo">Nowe hasło (min. 12 znaków, maks. 72 bajty)</label>
                    <input type="password" id="haslo" name="haslo" minlength="12" maxlength="72" autocomplete="new-password" required>

                    <label for="haslo_powtorz">Powtórz nowe hasło</label>
                    <input type="password" id="haslo_powtorz" name="haslo_powtorz" minlength="12" maxlength="72" autocomplete="new-password" required>

                    <button type="submit">Zapisz nowe hasło</button>
                </form>

            <?php elseif ($tryb === 'blad_linku'): ?>
                <h2>Nieprawidłowy lub wygasły link</h2>
                <p role="alert"><?= $esc($blad) ?></p>
                <p><a href="reset_hasla.php">Poproś o nowy link resetujący</a></p>

            <?php else: ?>
                <h2>Przypomnienie hasła</h2>
                <?php if ($komunikat !== ''): ?>
                    <p role="status"><?= $esc($komunikat) ?></p>
                <?php endif; ?>
                <?php if ($blad !== ''): ?>
                    <p role="alert"><?= $esc($blad) ?></p>
                <?php endif; ?>
                <form method="post" action="reset_hasla.php" class="formularz-cms">
                    <input type="hidden" name="csrf_token" value="<?= $esc($csrfReset) ?>">
                    <input type="hidden" name="akcja" value="prosba">

                    <label for="reset-email">Adres e-mail przypisany do konta administratora</label>
                    <input type="email" id="reset-email" name="email" value="<?= $esc($emailWartosc) ?>" maxlength="254" required>

                    <button type="submit">Wyślij link resetujący</button>
                </form>
            <?php endif; ?>
        </section>
    </main>

    <footer>
        <p>Wersja v1.8</p>
    </footer>
</body>
</html>

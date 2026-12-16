<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../cfg_auth.php';
require_once __DIR__ . '/cfg_admin.php';
require_once __DIR__ . '/html_purifier_helper.php';

UruchomSesjeBezpiecznie();
ZapewnijTokenCsrf('csrf_admin');

function WyczyscStanLogowaniaPanelu(): void
{
    unset(
        $_SESSION['admin_zalogowany'],
        $_SESSION['admin_id'],
        $_SESSION['admin_session_version'],
        $_SESSION['csrf_admin']
    );
    $_SESSION['csrf_admin'] = bin2hex(random_bytes(32));
}

function SprawdzSesjeAdministratora(PDO $pdoAuth): bool
{
    $maFlagiSesji = !empty($_SESSION['admin_zalogowany'])
        && $_SESSION['admin_zalogowany'] === true
        && isset($_SESSION['admin_id'], $_SESSION['admin_session_version'])
        && is_int($_SESSION['admin_id'])
        && is_int($_SESSION['admin_session_version']);

    if (!$maFlagiSesji) {
        return false;
    }

    try {
        $verStmt = $pdoAuth->prepare('SELECT session_version FROM admin_accounts WHERE id = :id LIMIT 1');
        $verStmt->execute([':id' => $_SESSION['admin_id']]);
        $kontoSesji = $verStmt->fetch(PDO::FETCH_ASSOC);

        if ($kontoSesji === false || (int) $kontoSesji['session_version'] !== $_SESSION['admin_session_version']) {
            WyczyscStanLogowaniaPanelu();

            return false;
        }

        return true;
    } catch (Throwable $e) {
        error_log('Błąd weryfikacji sesji panelu: ' . $e->getMessage());
        WyczyscStanLogowaniaPanelu();

        return false;
    }
}

function WalidujIdPodstrony(mixed $rawId): ?int
{
    if (!is_scalar($rawId) || is_bool($rawId)) {
        return null;
    }

    $trimmed = trim((string) $rawId);
    if (preg_match('/^[1-9][0-9]*$/', $trimmed) !== 1) {
        return null;
    }

    return (int) $trimmed;
}

function WalidujDanePodstrony(mixed $rawTytul, mixed $rawTresc, mixed $rawStatus): array
{
    $tytul = is_string($rawTytul) ? trim($rawTytul) : '';
    $tytulDlugosc = mb_strlen($tytul, 'UTF-8');
    $tytulOk = is_string($rawTytul) && $tytulDlugosc >= 1 && $tytulDlugosc <= 255;

    $oczyszczonaTresc = '';
    $trescOk = false;
    $serwerBlad = false;

    if (is_string($rawTresc)) {
        try {
            $oczyszczonaTresc = oczyscHtmlPodstrony($rawTresc);
            $trescBajty = strlen($oczyszczonaTresc);
            $trescOk = trim(strip_tags($oczyszczonaTresc)) !== '' && $trescBajty <= 60000;
        } catch (Throwable $e) {
            error_log('Błąd HTML Purifier: ' . $e->getMessage());
            $serwerBlad = true;
        }
    }

    if ($rawStatus === null) {
        $status = 0;
        $statusOk = true;
    } elseif (!is_array($rawStatus) && (string) $rawStatus === '1') {
        $status = 1;
        $statusOk = true;
    } else {
        $status = 0;
        $statusOk = false;
    }

    return [
        'ok' => !$serwerBlad && $tytulOk && $trescOk && $statusOk,
        'serwerBlad' => $serwerBlad,
        'tytul' => $tytul,
        'tresc' => $oczyszczonaTresc,
        'status' => $status,
    ];
}

$blad = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $rawToken = $_POST['csrf_token'] ?? null;
    $rawAkcja = $_POST['akcja'] ?? null;

    if (!is_string($rawAkcja) || !SprawdzTokenCsrf('csrf_admin', $rawToken)) {
        http_response_code(403);
        $blad = 'Błąd 403: Nieprawidłowy token CSRF.';
    } elseif ($rawAkcja === 'zaloguj') {
        $login = $_POST['login'] ?? '';
        $haslo = $_POST['haslo'] ?? '';

        if (is_string($login) && is_string($haslo)) {
            $loginPrzyciety = trim($login);
            if ($loginPrzyciety !== '') {
                try {
                    $authStmt = $pdoAuth->prepare(
                        'SELECT id, password_hash, session_version
                         FROM admin_accounts
                         WHERE login = :login
                         LIMIT 1'
                    );
                    $authStmt->execute([':login' => $loginPrzyciety]);
                    $konto = $authStmt->fetch(PDO::FETCH_ASSOC);

                    if ($konto !== false && password_verify($haslo, (string) $konto['password_hash'])) {
                        session_regenerate_id(true);
                        $_SESSION['admin_zalogowany'] = true;
                        $_SESSION['admin_id'] = (int) $konto['id'];
                        $_SESSION['admin_session_version'] = (int) $konto['session_version'];
                        $_SESSION['csrf_admin'] = bin2hex(random_bytes(32));
                        header('Location: admin.php', true, 303);
                        exit;
                    }
                } catch (Throwable $e) {
                    error_log('Błąd logowania do panelu: ' . $e->getMessage());
                    http_response_code(500);
                    $blad = 'Błąd 500: Wewnętrzny błąd serwera podczas logowania.';
                }
            }
        }

        if ($blad === '') {
            $blad = 'Nieprawidłowy login lub hasło.';
        }
    } elseif (!SprawdzSesjeAdministratora($pdoAuth)) {
        http_response_code(403);
        $blad = ($rawAkcja === 'wyloguj')
            ? 'Błąd 403: Brak aktywnej sesji.'
            : 'Błąd 403: Brak uprawnień.';
    } elseif ($rawAkcja === 'wyloguj') {
        WyczyscStanLogowaniaPanelu();
        header('Location: admin.php', true, 303);
        exit;
    } elseif ($rawAkcja === 'zapisz_edycje') {
        $id = WalidujIdPodstrony($_POST['id'] ?? null);
        $walidacja = WalidujDanePodstrony(
            $_POST['page_title'] ?? null,
            $_POST['page_content'] ?? null,
            $_POST['status'] ?? null
        );

        if ($walidacja['serwerBlad']) {
            http_response_code(500);
            $blad = 'Błąd 500: Wewnętrzny błąd serwera podczas przetwarzania treści.';
        } elseif ($id === null || !$walidacja['ok']) {
            http_response_code(400);
            $blad = 'Błąd 400: Niepoprawne dane formularza edycji.';
        } else {
            try {
                $checkStmt = $pdoAdmin->prepare('SELECT id FROM page_list WHERE id = :id LIMIT 1');
                $checkStmt->execute([':id' => $id]);

                if ($checkStmt->fetch(PDO::FETCH_ASSOC) === false) {
                    http_response_code(404);
                    $blad = 'Błąd 404: Nie znaleziono podstrony do edycji.';
                } else {
                    $updStmt = $pdoAdmin->prepare(
                        'UPDATE page_list
                         SET page_title = :tytul, page_content = :tresc, status = :status
                         WHERE id = :id'
                    );
                    $updStmt->execute([
                        ':tytul' => $walidacja['tytul'],
                        ':tresc' => $walidacja['tresc'],
                        ':status' => $walidacja['status'],
                        ':id' => $id,
                    ]);
                    header('Location: admin.php?sukces=edytowano', true, 303);
                    exit;
                }
            } catch (Throwable $e) {
                error_log('Błąd UPDATE page_list w panelu: ' . $e->getMessage());
                http_response_code(500);
                $blad = 'Błąd 500: Wewnętrzny błąd serwera podczas zapisu zmian.';
            }
        }
    } elseif ($rawAkcja === 'dodaj') {
        $rawAlias = $_POST['alias'] ?? null;
        $alias = is_string($rawAlias) ? strtolower(trim($rawAlias)) : '';
        $aliasDlugosc = strlen($alias);
        $aliasOk = is_string($rawAlias)
            && $aliasDlugosc >= 1
            && $aliasDlugosc <= 20
            && preg_match('/^[a-z0-9-]+$/', $alias) === 1;

        $walidacja = WalidujDanePodstrony(
            $_POST['page_title'] ?? null,
            $_POST['page_content'] ?? null,
            $_POST['status'] ?? null
        );

        if ($walidacja['serwerBlad']) {
            http_response_code(500);
            $blad = 'Błąd 500: Wewnętrzny błąd serwera podczas przetwarzania treści.';
        } elseif (!$aliasOk || !$walidacja['ok']) {
            http_response_code(400);
            $blad = 'Błąd 400: Niepoprawne dane nowej podstrony (alias: małe litery, cyfry, myślnik, maks. 20 znaków).';
        } else {
            try {
                $dupStmt = $pdoAdmin->prepare('SELECT id FROM page_list WHERE alias = :alias LIMIT 1');
                $dupStmt->execute([':alias' => $alias]);

                if ($dupStmt->fetch(PDO::FETCH_ASSOC) !== false) {
                    http_response_code(409);
                    $blad = 'Błąd 409: Podstrona o takim aliasie już istnieje.';
                } else {
                    $insStmt = $pdoAdmin->prepare(
                        'INSERT INTO page_list (alias, page_title, page_content, status)
                         VALUES (:alias, :tytul, :tresc, :status)'
                    );
                    $insStmt->execute([
                        ':alias' => $alias,
                        ':tytul' => $walidacja['tytul'],
                        ':tresc' => $walidacja['tresc'],
                        ':status' => $walidacja['status'],
                    ]);
                    header('Location: admin.php?sukces=dodano', true, 303);
                    exit;
                }
            } catch (Throwable $e) {
                error_log('Błąd INSERT page_list w panelu: ' . $e->getMessage());
                http_response_code(500);
                $blad = 'Błąd 500: Wewnętrzny błąd serwera podczas dodawania podstrony.';
            }
        }
    } elseif ($rawAkcja === 'potwierdz_usun') {
        $id = WalidujIdPodstrony($_POST['id'] ?? null);

        if ($id === null) {
            http_response_code(400);
            $blad = 'Błąd 400: Niepoprawny identyfikator podstrony do usunięcia.';
        } else {
            try {
                $selStmt = $pdoAdmin->prepare('SELECT id, alias FROM page_list WHERE id = :id LIMIT 1');
                $selStmt->execute([':id' => $id]);
                $rekord = $selStmt->fetch(PDO::FETCH_ASSOC);

                if ($rekord === false) {
                    http_response_code(404);
                    $blad = 'Błąd 404: Podstrona do usunięcia nie istnieje.';
                } elseif ((string) $rekord['alias'] === 'glowna') {
                    http_response_code(403);
                    $blad = 'Błąd 403: Nie można usunąć strony głównej (glowna).';
                } else {
                    $delStmt = $pdoAdmin->prepare('DELETE FROM page_list WHERE id = :id');
                    $delStmt->execute([':id' => $id]);
                    header('Location: admin.php?sukces=usunieto', true, 303);
                    exit;
                }
            } catch (Throwable $e) {
                error_log('Błąd DELETE page_list w panelu: ' . $e->getMessage());
                http_response_code(500);
                $blad = 'Błąd 500: Wewnętrzny błąd serwera podczas usuwania podstrony.';
            }
        }
    } else {
        http_response_code(400);
        $blad = 'Błąd 400: Nieprawidłowa akcja formularza.';
    }
}

$zalogowany = SprawdzSesjeAdministratora($pdoAuth);

$tryb = 'lista';
$edycjaRekord = null;
$rawGetAkcja = $_GET['akcja'] ?? null;

if ($zalogowany && $blad === '' && is_string($rawGetAkcja)) {
    if ($rawGetAkcja === 'edytuj') {
        $editId = WalidujIdPodstrony($_GET['id'] ?? null);

        if ($editId === null) {
            http_response_code(400);
            $blad = 'Błąd 400: Niepoprawny identyfikator podstrony.';
        } else {
            try {
                $selStmt = $pdoAdmin->prepare(
                    'SELECT id, alias, page_title, page_content, status
                     FROM page_list
                     WHERE id = :id
                     LIMIT 1'
                );
                $selStmt->execute([':id' => $editId]);
                $rekord = $selStmt->fetch(PDO::FETCH_ASSOC);

                if ($rekord === false) {
                    http_response_code(404);
                    $blad = 'Błąd 404: Podstrona o wskazanym ID nie istnieje.';
                } else {
                    $tryb = 'edytuj';
                    $edycjaRekord = $rekord;
                }
            } catch (Throwable $e) {
                error_log('Błąd odczytu rekordu do edycji: ' . $e->getMessage());
                http_response_code(500);
                $blad = 'Błąd 500: Wewnętrzny błąd serwera podczas odczytu rekordu.';
            }
        }
    } elseif ($rawGetAkcja === 'nowa') {
        $tryb = 'nowa';
    }
}

$podstrony = [];

if ($zalogowany && $blad === '' && $tryb === 'lista') {
    try {
        $stmt = $pdoAdmin->query('SELECT id, alias, page_title, status FROM page_list ORDER BY id ASC');
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $podstrony[] = $row;
        }
    } catch (Throwable $e) {
        error_log('Błąd odczytu page_list w panelu: ' . $e->getMessage());
        http_response_code(500);
        $blad = 'Błąd 500: Wewnętrzny błąd serwera podczas pobierania danych.';
        $podstrony = [];
    }
}

function FormularzLogowania(string $csrf, string $blad = '', string $komunikat = ''): void
{
    $esc = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ?>
    <h2>Logowanie do panelu</h2>
    <?php if ($komunikat !== ''): ?>
        <p role="status"><?= $esc($komunikat) ?></p>
    <?php endif; ?>
    <?php if ($blad !== ''): ?>
        <p role="alert"><?= $esc($blad) ?></p>
    <?php endif; ?>
    <form method="post" action="admin.php" class="formularz-cms">
        <input type="hidden" name="csrf_token" value="<?= $esc($csrf) ?>">
        <input type="hidden" name="akcja" value="zaloguj">
        <label for="login">Login</label>
        <input type="text" id="login" name="login" required>
        <label for="haslo">Hasło</label>
        <input type="password" id="haslo" name="haslo" required>
        <button type="submit">Zaloguj</button>
    </form>
    <p><a href="../reset_hasla.php">Nie pamiętam hasła</a></p>
    <?php
}

function ListaPodstron(array $podstrony, string $csrf): void
{
    $esc = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ?>
    <section>
        <h2>Lista podstron</h2>
        <p>
            <a href="admin.php?akcja=nowa">Nowa podstrona</a>
            |
            <a href="../index.php?idp=glowna">Wróć do sklepu</a>
        </p>
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Alias</th>
                    <th>Tytuł</th>
                    <th>Status</th>
                    <th>Akcje</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($podstrony as $row): ?>
                    <?php
                    $id = (int) $row['id'];
                    $alias = (string) $row['alias'];
                    $tytul = (string) $row['page_title'];
                    $status = ((int) $row['status'] === 1) ? 'Opublikowana (1)' : 'Szkic (0)';
                    ?>
                    <tr>
                        <td><?= $id ?></td>
                        <td><?= $esc($alias) ?></td>
                        <td><?= $esc($tytul) ?></td>
                        <td><?= $esc($status) ?></td>
                        <td>
                            <a href="admin.php?akcja=edytuj&amp;id=<?= $id ?>">Edytuj</a>
                            <?php if ($alias !== 'glowna'): ?>
                                <form method="post" action="admin.php" class="formularz-cms">
                                    <input type="hidden" name="csrf_token" value="<?= $esc($csrf) ?>">
                                    <input type="hidden" name="akcja" value="potwierdz_usun">
                                    <input type="hidden" name="id" value="<?= $id ?>">
                                    <button type="submit">Usuń</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>
    <?php
}

function EdytujPodstrone(array $podstrona, string $csrf, string $blad = ''): void
{
    $esc = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $id = (int) $podstrona['id'];
    $alias = (string) $podstrona['alias'];
    $tytul = (string) $podstrona['page_title'];
    $tresc = (string) $podstrona['page_content'];
    $status = ((int) $podstrona['status'] === 1);
    ?>
    <section>
        <h2>Edytuj podstronę</h2>
        <p><a href="admin.php">Wróć do listy podstron</a></p>
        <?php if ($blad !== ''): ?>
            <p role="alert"><?= $esc($blad) ?></p>
        <?php endif; ?>
        <form method="post" action="admin.php" class="formularz-cms">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrf) ?>">
            <input type="hidden" name="akcja" value="zapisz_edycje">
            <input type="hidden" name="id" value="<?= $id ?>">

            <p><strong>Alias (niezmienny):</strong> <?= $esc($alias) ?></p>

            <label for="page_title">Tytuł</label>
            <input type="text" id="page_title" name="page_title" value="<?= $esc($tytul) ?>" maxlength="255" required>

            <label for="page_content">Treść HTML</label>
            <textarea id="page_content" name="page_content" rows="10" cols="60" required><?= $esc($tresc) ?></textarea>

            <label for="status">
                <input type="checkbox" id="status" name="status" value="1"<?= $status ? ' checked' : '' ?> style="width: auto;">
                Opublikowana
            </label>

            <button type="submit">Zapisz zmiany</button>
        </form>
    </section>
    <?php
}

function DodajNowaPodstrone(string $csrf, string $blad = '', array $stareDane = []): void
{
    $esc = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $alias = (string) ($stareDane['alias'] ?? '');
    $tytul = (string) ($stareDane['page_title'] ?? '');
    $tresc = (string) ($stareDane['page_content'] ?? '');
    $status = !empty($stareDane['status']);
    ?>
    <section>
        <h2>Nowa podstrona</h2>
        <p><a href="admin.php">Wróć do listy podstron</a></p>
        <?php if ($blad !== ''): ?>
            <p role="alert"><?= $esc($blad) ?></p>
        <?php endif; ?>
        <form method="post" action="admin.php" class="formularz-cms">
            <input type="hidden" name="csrf_token" value="<?= $esc($csrf) ?>">
            <input type="hidden" name="akcja" value="dodaj">

            <label for="alias">Alias</label>
            <input type="text" id="alias" name="alias" value="<?= $esc($alias) ?>" maxlength="20" pattern="[a-z0-9-]+" required>

            <label for="page_title">Tytuł</label>
            <input type="text" id="page_title" name="page_title" value="<?= $esc($tytul) ?>" maxlength="255" required>

            <label for="page_content">Treść HTML</label>
            <textarea id="page_content" name="page_content" rows="10" cols="60" required><?= $esc($tresc) ?></textarea>

            <label for="status">
                <input type="checkbox" id="status" name="status" value="1"<?= $status ? ' checked' : '' ?> style="width: auto;">
                Opublikowana
            </label>

            <button type="submit">Dodaj podstronę</button>
        </form>
    </section>
    <?php
}

$csrfAdmin = ZapewnijTokenCsrf('csrf_admin');
$rawSukces = $_GET['sukces'] ?? null;
$sukces = is_string($rawSukces) ? $rawSukces : '';
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CMS</title>
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
    <header>
        <h1>Panel CMS</h1>
        <nav aria-label="Nawigacja">
            <a href="../index.php?idp=glowna">Strona główna</a>
            <?php if ($zalogowany): ?>
                <form method="post" action="admin.php" class="formularz-cms">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfAdmin, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                    <input type="hidden" name="akcja" value="wyloguj">
                    <button type="submit">Wyloguj</button>
                </form>
            <?php endif; ?>
        </nav>
    </header>
    <main>
        <?php if (!$zalogowany): ?>
            <?php
            $komunikatLogowania = ($sukces === 'haslo_zmienione')
                ? 'Hasło zostało zmienione. Zaloguj się nowym hasłem.'
                : '';
            FormularzLogowania($csrfAdmin, $blad, $komunikatLogowania);
            ?>
        <?php elseif ($blad !== ''): ?>
            <p role="alert"><?= htmlspecialchars($blad, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
        <?php else: ?>
            <?php if ($sukces === 'edytowano'): ?>
                <p role="status">Zapisano zmiany podstrony.</p>
            <?php elseif ($sukces === 'dodano'): ?>
                <p role="status">Dodano nową podstronę.</p>
            <?php elseif ($sukces === 'usunieto'): ?>
                <p role="status">Usunięto podstronę.</p>
            <?php endif; ?>
            <?php if ($tryb === 'edytuj' && is_array($edycjaRekord)): ?>
                <?php EdytujPodstrone($edycjaRekord, $csrfAdmin, $blad); ?>
            <?php elseif ($tryb === 'nowa'): ?>
                <?php DodajNowaPodstrone($csrfAdmin, $blad); ?>
            <?php else: ?>
                <?php ListaPodstron($podstrony, $csrfAdmin); ?>
            <?php endif; ?>
        <?php endif; ?>
    </main>
    <footer>
        <p>Wersja v1.8</p>
    </footer>
</body>
</html>

<?php
declare(strict_types=1);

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

require_once __DIR__ . '/../cfg_auth.php';
require_once __DIR__ . '/cfg_admin.php';
require_once __DIR__ . '/html_purifier_helper.php';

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

if (!isset($_SESSION['csrf_admin']) || !is_string($_SESSION['csrf_admin'])) {
    $_SESSION['csrf_admin'] = bin2hex(random_bytes(32));
}

$blad = '';
$zalogowany = !empty($_SESSION['admin_zalogowany'])
    && $_SESSION['admin_zalogowany'] === true
    && isset($_SESSION['admin_id'], $_SESSION['admin_session_version'])
    && is_int($_SESSION['admin_id'])
    && is_int($_SESSION['admin_session_version']);

if ($zalogowany) {
    try {
        $verStmt = $pdoAuth->prepare('SELECT session_version FROM admin_accounts WHERE id = :id LIMIT 1');
        $verStmt->execute([':id' => $_SESSION['admin_id']]);
        $kontoSesji = $verStmt->fetch(PDO::FETCH_ASSOC);

        if ($kontoSesji === false || (int) $kontoSesji['session_version'] !== $_SESSION['admin_session_version']) {
            WyczyscStanLogowaniaPanelu();
            $zalogowany = false;
        }
    } catch (Throwable $e) {
        error_log('Błąd weryfikacji sesji panelu: ' . $e->getMessage());
        WyczyscStanLogowaniaPanelu();
        $zalogowany = false;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    $akcja = $_POST['akcja'] ?? '';

    if (!is_string($token) || !is_string($akcja) || !hash_equals($_SESSION['csrf_admin'], $token)) {
        http_response_code(403);
        $blad = 'Błąd 403: Nieprawidłowy token CSRF.';
    } elseif ($akcja === 'zaloguj') {
        $login = $_POST['login'] ?? '';
        $haslo = $_POST['haslo'] ?? '';

        if (is_string($login) && is_string($haslo)) {
            $loginPrzyciety = trim($login);
            if ($loginPrzyciety !== '') {
                try {
                    $authStmt = $pdoAuth->prepare(
                        'SELECT id, password_hash, session_version FROM admin_accounts WHERE login = :login LIMIT 1'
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

    } elseif ($akcja === 'wyloguj') {
        if (!$zalogowany) {
            http_response_code(403);
            $blad = 'Błąd 403: Brak aktywnej sesji.';
        } else {
            WyczyscStanLogowaniaPanelu();
            header('Location: admin.php', true, 303);
            exit;
        }

    } elseif (!$zalogowany) {
        http_response_code(403);
        $blad = 'Błąd 403: Brak uprawnień.';

    } elseif ($akcja === 'zapisz_edycje') {
        $rawId = $_POST['id'] ?? null;
        $rawTytul = $_POST['page_title'] ?? null;
        $rawTresc = $_POST['page_content'] ?? null;
        $rawStatus = $_POST['status'] ?? null;

        $idOk = is_scalar($rawId) && !is_bool($rawId)
            && preg_match('/^[1-9][0-9]*$/', trim((string) $rawId)) === 1;
        $id = $idOk ? (int) trim((string) $rawId) : 0;

        $tytul = is_string($rawTytul) ? trim($rawTytul) : '';
        $tytulDlugosc = mb_strlen($tytul, 'UTF-8');
        $tytulOk = is_string($rawTytul) && $tytulDlugosc >= 1 && $tytulDlugosc <= 255;

        $oczyszczonaTresc = '';
        $trescOk = false;

        if (is_string($rawTresc)) {
            try {
                $oczyszczonaTresc = oczyscHtmlPodstrony($rawTresc);
                $trescBajty = strlen($oczyszczonaTresc);
                $trescOk = trim(strip_tags($oczyszczonaTresc)) !== '' && $trescBajty <= 60000;
            } catch (Throwable $e) {
                error_log('Błąd HTML Purifier: ' . $e->getMessage());
                http_response_code(500);
                $blad = 'Błąd 500: Wewnętrzny błąd serwera podczas przetwarzania treści.';
                $trescOk = true;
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

        if ($blad === '') {
            if (!$idOk || !$tytulOk || !$trescOk || !$statusOk) {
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
                            'UPDATE page_list SET page_title = :tytul, page_content = :tresc, status = :status WHERE id = :id'
                        );
                        $updStmt->execute([
                            ':tytul' => $tytul,
                            ':tresc' => $oczyszczonaTresc,
                            ':status' => $status,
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
        }
    } elseif ($akcja === 'dodaj') {
        $rawAlias = $_POST['alias'] ?? null;
        $rawTytul = $_POST['page_title'] ?? null;
        $rawTresc = $_POST['page_content'] ?? null;
        $rawStatus = $_POST['status'] ?? null;

        $alias = is_string($rawAlias) ? strtolower(trim($rawAlias)) : '';
        $aliasDlugosc = strlen($alias);
        $aliasOk = is_string($rawAlias)
            && $aliasDlugosc >= 1
            && $aliasDlugosc <= 100
            && preg_match('/^[a-z0-9-]+$/', $alias) === 1;

        $tytul = is_string($rawTytul) ? trim($rawTytul) : '';
        $tytulDlugosc = mb_strlen($tytul, 'UTF-8');
        $tytulOk = is_string($rawTytul) && $tytulDlugosc >= 1 && $tytulDlugosc <= 255;

        $oczyszczonaTresc = '';
        $trescOk = false;

        if (is_string($rawTresc)) {
            try {
                $oczyszczonaTresc = oczyscHtmlPodstrony($rawTresc);
                $trescBajty = strlen($oczyszczonaTresc);
                $trescOk = trim(strip_tags($oczyszczonaTresc)) !== '' && $trescBajty <= 60000;
            } catch (Throwable $e) {
                error_log('Błąd HTML Purifier przy dodawaniu: ' . $e->getMessage());
                http_response_code(500);
                $blad = 'Błąd 500: Wewnętrzny błąd serwera podczas przetwarzania treści.';
                $trescOk = true;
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

        if ($blad === '') {
            if (!$aliasOk || !$tytulOk || !$trescOk || !$statusOk) {
                http_response_code(400);
                $blad = 'Błąd 400: Niepoprawne dane nowej podstrony (alias: małe litery, cyfry, myślnik).';
            } else {
                try {
                    $dupStmt = $pdoAdmin->prepare('SELECT id FROM page_list WHERE alias = :alias LIMIT 1');
                    $dupStmt->execute([':alias' => $alias]);
                    if ($dupStmt->fetch(PDO::FETCH_ASSOC) !== false) {
                        http_response_code(409);
                        $blad = 'Błąd 409: Podstrona o takim aliasie już istnieje.';
                    } else {
                        $insStmt = $pdoAdmin->prepare(
                            'INSERT INTO page_list (alias, page_title, page_content, status) VALUES (:alias, :tytul, :tresc, :status)'
                        );
                        $insStmt->execute([
                            ':alias' => $alias,
                            ':tytul' => $tytul,
                            ':tresc' => $oczyszczonaTresc,
                            ':status' => $status,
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
        }
    } elseif ($akcja === 'potwierdz_usun') {
        $rawId = $_POST['id'] ?? null;
        $idOk = is_scalar($rawId) && !is_bool($rawId)
            && preg_match('/^[1-9][0-9]*$/', trim((string) $rawId)) === 1;
        $id = $idOk ? (int) trim((string) $rawId) : 0;

        if (!$idOk) {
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
    }
}

$tryb = 'lista';
$edycjaRekord = null;

if ($zalogowany && $blad === '' && isset($_GET['akcja'])) {
    if ($_GET['akcja'] === 'edytuj') {
        $rawGetId = $_GET['id'] ?? null;
        if (!is_scalar($rawGetId) || is_bool($rawGetId) || preg_match('/^[1-9][0-9]*$/', trim((string) $rawGetId)) !== 1) {
            http_response_code(400);
            $blad = 'Błąd 400: Niepoprawny identyfikator podstrony.';
        } else {
            $editId = (int) trim((string) $rawGetId);
            try {
                $selStmt = $pdoAdmin->prepare(
                    'SELECT id, alias, page_title, page_content, status FROM page_list WHERE id = :id LIMIT 1'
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
    } elseif ($_GET['akcja'] === 'nowa') {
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
            <input type="text" id="alias" name="alias" value="<?= $esc($alias) ?>" maxlength="100" pattern="[a-z0-9-]+" required>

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
            <a href="../index.php?idp=glowna">Strona głowna</a>
            <?php if ($zalogowany): ?>
                <form method="post" action="admin.php" class="formularz-cms">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_admin'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
                    <input type="hidden" name="akcja" value="wyloguj">
                    <button type="submit">Wyloguj</button>
                </form>
            <?php endif; ?>
        </nav>
    </header>
    <main>
        <?php if (!$zalogowany): ?>
            <?php
            $komunikatLogowania = (isset($_GET['sukces']) && $_GET['sukces'] === 'haslo_zmienione')
                ? 'Hasło zostało zmienione. Zaloguj się nowym hasłem.'
                : '';
            FormularzLogowania($_SESSION['csrf_admin'], $blad, $komunikatLogowania);
            ?>
        <?php elseif ($blad !== ''): ?>
            <p role="alert"><?= htmlspecialchars($blad, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
        <?php else: ?>
            <?php if (isset($_GET['sukces']) && $_GET['sukces'] === 'edytowano'): ?>
                <p role="status">Zapisano zmiany podstrony.</p>
            <?php elseif (isset($_GET['sukces']) && $_GET['sukces'] === 'dodano'): ?>
                <p role="status">Dodano nową podstronę.</p>
            <?php elseif (isset($_GET['sukces']) && $_GET['sukces'] === 'usunieto'): ?>
                <p role="status">Usunięto podstronę.</p>
            <?php endif; ?>
            <?php if ($tryb === 'edytuj' && is_array($edycjaRekord)): ?>
                <?php EdytujPodstrone($edycjaRekord, $_SESSION['csrf_admin'], $blad); ?>
            <?php elseif ($tryb === 'nowa'): ?>
                <?php DodajNowaPodstrone($_SESSION['csrf_admin'], $blad); ?>
            <?php else: ?>
                <?php ListaPodstron($podstrony, $_SESSION['csrf_admin']); ?>
            <?php endif; ?>
        <?php endif; ?>
    </main>
    <footer>
        <p>Wersja v1.7</p>
    </footer>
</body>
</html>
<?php
declare(strict_types=1);

require_once __DIR__ . '/cfg.php';
require_once __DIR__ . '/showpage.php';
require_once __DIR__ . '/contact.php';

$idProjektu = 'v1.8';
$rawIdp = $_GET['idp'] ?? '';

if ($rawIdp === '') {
    $alias = 'glowna';
    $validFormat = true;
} elseif (is_string($rawIdp) && preg_match('/^[a-z0-9-]{1,20}$/', $rawIdp) === 1) {
    $alias = $rawIdp;
    $validFormat = true;
} else {
    $alias = '';
    $validFormat = false;
}

$kodBledu = 200;
$komunikatBledu = '';
$aktywnyTytul = 'Błąd';
$page = null;
$menuItems = [];
$kontaktBlad = '';
$kontaktDane = [];
$kontaktWyslano = false;

try {
    $menuStmt = $pdo->query('SELECT alias, page_title FROM page_list WHERE status = 1 ORDER BY id');
    $menuItems = $menuStmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$validFormat) {
        http_response_code(404);
        $kodBledu = 404;
        $komunikatBledu = 'Błąd 404: Nie znaleziono żądanej podstrony.';
    } else {
        $page = PokazPodstrone($pdo, $alias);
        if ($page === null) {
            http_response_code(404);
            $kodBledu = 404;
            $komunikatBledu = 'Błąd 404: Nie znaleziono żądanej podstrony.';
        } else {
            $aktywnyTytul = (string) $page['page_title'];
            if ($alias === 'kontakt') {
                UruchomSesjeBezpiecznie();
                if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                    $wynikKontaktu = WyslijMailKontakt();
                    $kontaktBlad = (string) ($wynikKontaktu['blad'] ?? '');
                    $kontaktDane = (array) ($wynikKontaktu['dane'] ?? []);
                } else {
                    ZapewnijTokenCsrf('csrf_kontakt');
                    $rawWyslano = $_GET['wyslano'] ?? null;
                    $kontaktWyslano = is_string($rawWyslano) && $rawWyslano === '1';
                }
            }
        }
    }
} catch (Throwable $e) {
    error_log('Błąd odczytu strony publicznej: ' . $e->getMessage());
    http_response_code(500);
    $kodBledu = 500;
    $komunikatBledu = 'Błąd 500: Wewnętrzny błąd serwera.';
}
?>
<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($aktywnyTytul, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> - Sklep Rowerowy</title>
    <link rel="stylesheet" href="css/style.css">
    <script src="js/main.js" defer></script>
    <script src="vendor/jquery-4.0.0.min.js" defer></script>
    <script src="js/lab3.js" defer></script>
</head>

<body>
    <header>
        <h1>Rowerowy Sklep</h1>

        <input type="search" id="szukaj" placeholder="Szukaj ">
        <p id="licznik" aria-live="polite"></p>

        <nav aria-label="Menu glowne">
            <?php
            foreach ($menuItems as $item) {
                $itemAlias = (string) $item['alias'];
                $itemTitle = (string) $item['page_title'];
                $aria = ($itemAlias === $alias && $kodBledu === 200) ? ' aria-current="page"' : '';
                echo '<a href="index.php?idp='
                    . htmlspecialchars($itemAlias, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    . '"' . $aria . '>'
                    . htmlspecialchars($itemTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    . '</a>';
            }
            ?>
            <a href="lab4.php">Katalog PHP</a>
            <button type="button" id="przycisk-motywu" aria-pressed="false">Tryb Ciemny</button>
        </nav>
    </header>

    <main>
        <?php
        if ($kodBledu !== 200 || $page === null) {
            echo '<p style="color: red; font-weight: bold; padding: 20px;">'
                . htmlspecialchars($komunikatBledu, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</p>';
            echo '<p style="padding: 0 20px;"><a href="index.php">Powrót do strony głównej</a></p>';
        } else {
            echo $page['page_content'];
            if ($alias === 'kontakt') {
                PokazKontakt($kontaktBlad, $kontaktDane, $kontaktWyslano);
            }
        }
        ?>
    </main>

    <footer>
        <p>&copy; 11.2026 Programowanie Aplikacji www - <?php echo htmlspecialchars($idProjektu, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></p>
    </footer>
</body>
</html>

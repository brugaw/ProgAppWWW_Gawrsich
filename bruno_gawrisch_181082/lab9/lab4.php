<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/produkty.php';

UruchomSesjeBezpiecznie();

$idGrp = 'Grupa 3';
$komunikatBlednyPost = '';
$esc = fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $idPost = filter_input(INPUT_POST, 'produkt', FILTER_VALIDATE_INT);
    $iloscPost = filter_input(INPUT_POST, 'ilosc', FILTER_VALIDATE_INT);

    if ($idPost === false || $idPost === null || $iloscPost === false || $iloscPost === null) {
        http_response_code(400);
        $komunikatBlednyPost = 'Błąd: Przesłane dane muszą być liczbami całkowitymi.';
    } else {
        $znalezionyProdukt = null;
        foreach ($produkty as $element) {
            if ($element['id'] === $idPost) {
                $znalezionyProdukt = $element;
                break;
            }
        }

        if ($znalezionyProdukt === null) {
            http_response_code(400);
            $komunikatBlednyPost = 'Błąd: Taki produkt nie istnieje w katalogu.';
        } elseif ($iloscPost < 1 || $iloscPost > 5) {
            http_response_code(400);
            $komunikatBlednyPost = 'Błąd: Możesz zamówić od 1 do 5 sztuk.';
        } elseif ($iloscPost > $znalezionyProdukt['stan']) {
            http_response_code(400);
            $komunikatBlednyPost = 'Błąd: Brak wystarczającej ilości towaru w magazynie (maksymalnie: '
                . $znalezionyProdukt['stan'] . ').';
        } else {
            $_SESSION['ostatni_wybor'] = [
                'id' => $idPost,
                'ilosc' => $iloscPost,
            ];

            header('Location: lab4.php', true, 303);
            exit;
        }
    }
}

$rawKategoria = $_GET['kategoria'] ?? 'wszystkie';
$nieznanaKategoria = false;
if (!is_string($rawKategoria) || !in_array($rawKategoria, ['wszystkie', 'ksiazki', 'akcesoria'], true)) {
    $nieznanaKategoria = true;
    $filtr = 'wszystkie';
} else {
    $filtr = $rawKategoria;
}

include __DIR__ . '/includes/naglowek.php';
?>
    <section class="karta" style="margin-bottom: 2rem; border-color: var(--kolor-akcentu);">
        <h2>Twój koszyk (Sesja)</h2>
        <?php
        if (isset($_SESSION['ostatni_wybor']) && is_array($_SESSION['ostatni_wybor'])) {
            $zapisaneId = (int) ($_SESSION['ostatni_wybor']['id'] ?? 0);
            $zapisanaIlosc = (int) ($_SESSION['ostatni_wybor']['ilosc'] ?? 0);

            $nazwaZapisana = 'Nieznany produkt';
            foreach ($produkty as $element) {
                if ($element['id'] === $zapisaneId) {
                    $nazwaZapisana = (string) $element['nazwa'];
                    break;
                }
            }
            echo '<p>Ostatnio dodano: <strong>' . $esc($nazwaZapisana) . '</strong> (sztuk: ' . $zapisanaIlosc . ')</p>';
        } else {
            echo '<p>Koszyk jest pusty. Zapisz swój pierwszy wybór z katalogu.</p>';
        }
        ?>
    </section>

    <?php if ($komunikatBlednyPost !== ''): ?>
        <p style="background: red; color: white; padding: 10px; border-radius: 4px; font-weight: bold;">
            <?= $esc($komunikatBlednyPost) ?>
        </p>
    <?php endif; ?>

    <section class="karta">
        <h2>Katalog - <?= $esc($idGrp) ?></h2>
        <p>
            <a href="index.php">Powrót do strony głównej</a>
        </p>
        <form method="get" action="lab4.php" style="margin-bottom: 2rem; padding: 1rem; background: var(--kolor-karty); border-radius: 6px;">
            <label for="kategoria">Filtruj katalog:</label>
            <select name="kategoria" id="kategoria">
                <option value="wszystkie"<?= $filtr === 'wszystkie' ? ' selected' : '' ?>>Wszystkie</option>
                <option value="ksiazki"<?= $filtr === 'ksiazki' ? ' selected' : '' ?>>Książki i poradniki</option>
                <option value="akcesoria"<?= $filtr === 'akcesoria' ? ' selected' : '' ?>>Akcesoria rowerowe</option>
            </select>
            <button type="submit">Filtruj</button>
        </form>

        <section class="katalog">
        <?php
        if ($nieznanaKategoria) {
            echo '<p style="color: red; font-weight: bold; grid-column: 1 / -1;">Nieznana kategoria!</p>';
        }

        foreach ($produkty as $produkt) {
            if ($filtr === 'wszystkie' || $filtr === $produkt['kategoria']) {
                if ($produkt['stan'] === 0) {
                    $stanEtykieta = 'Niedostępny';
                } elseif ($produkt['stan'] >= 1 && $produkt['stan'] <= 5) {
                    $stanEtykieta = 'Niski stan';
                } else {
                    $stanEtykieta = 'Dostępny';
                }

                switch ($produkt['kategoria']) {
                    case 'ksiazki':
                        $katEtykieta = 'Książki i poradniki';
                        break;
                    case 'akcesoria':
                        $katEtykieta = 'Akcesoria rowerowe';
                        break;
                    default:
                        $katEtykieta = 'Inne';
                }

                echo '<article class="karta">';
                echo '<h3>' . $esc((string) $produkt['nazwa']) . '</h3>';
                echo '<p>Kategoria: ' . $esc($katEtykieta) . '</p>';
                echo '<p>Status: <strong>' . $esc($stanEtykieta) . '</strong> (na stanie: ' . (int) $produkt['stan'] . ')</p>';

                echo '<form method="post" action="lab4.php">';
                echo '<input type="hidden" name="produkt" value="' . (int) $produkt['id'] . '">';
                echo '<label>Ilość: <select name="ilosc">';

                for ($j = 1; $j <= 5; $j++) {
                    echo '<option value="' . $j . '">' . $j . '</option>';
                }

                echo '</select></label>';
                echo '<button type="submit" style="margin-top: 10px;">Zapisz wybór</button>';
                echo '</form>';
                echo '</article>';
            }
        }
        ?>
        </section>
    </section>

    </main>
    <footer>
        <p>&copy; 11.2026 Programowanie Aplikacji www - Lab 4 (v1.8)</p>
    </footer>
</body>
</html>

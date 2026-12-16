<?php
declare(strict_types=1);

$autoloadPath = __DIR__ . '/../vendor/autoload.php';
if (!is_file($autoloadPath)) {
    throw new RuntimeException('Brak pliku vendor/autoload.php.');
}
require_once $autoloadPath;

if (!class_exists('HTMLPurifier_Config')) {
    $purifierFallback = __DIR__ . '/../vendor/ezyang/htmlpurifier/library/HTMLPurifier.auto.php';
    if (is_file($purifierFallback)) {
        require_once $purifierFallback;
    }
}

function oczyscHtmlPodstrony(string $rawHtml): string
{
    static $purifier = null;

    if ($purifier === null) {
        $cacheDir = __DIR__ . '/cache/purifier';
        if (!is_dir($cacheDir) && !mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
            throw new RuntimeException('Nie można utworzyć katalogu cache dla HTML Purifier.');
        }

        $config = HTMLPurifier_Config::createDefault();
        $config->set('Core.Encoding', 'UTF-8');
        $config->set('Cache.SerializerPath', $cacheDir);

        $config->set('HTML.Allowed', implode(',', [
            'p[class|id]',
            'br',
            'hr',
            'div[class|id]',
            'span[class|id]',
            'h1[class|id]',
            'h2[class|id]',
            'h3[class|id]',
            'h4[class|id]',
            'strong',
            'b',
            'em',
            'i',
            'u',
            'ul[class|id]',
            'ol[class|id]',
            'li[class|id]',
            'a[href|title|class|id|target|rel]',
            'img[src|alt|title|width|height|class|id]',
            'table[class|id]',
            'thead',
            'tbody',
            'tr',
            'th[class|id]',
            'td[class|id]',
            'iframe[src|width|height|frameborder|allow|allowfullscreen|title|class|id]',
        ]));

        $config->set('HTML.SafeIframe', true);
        $config->set(
            'URI.SafeIframeRegexp',
            '%^(https?:)?//(www\.youtube\.com/embed/|player\.vimeo\.com/video/)%'
        );

        $config->set('URI.AllowedSchemes', [
            'http' => true,
            'https' => true,
            'mailto' => true,
        ]);

        $purifier = new HTMLPurifier($config);
    }

    return $purifier->purify($rawHtml);
}

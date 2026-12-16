<?php
declare(strict_types=1);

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

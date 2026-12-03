<?php
declare(strict_types=1);

$adminLogin = 'admin';
$adminPasswordHash = '$2y$10$o62QeUaqMucsgm0TVLPe9eYa/q9Vj14Pi3WszV2NGobm5lKEirhnK';

try {
    $pdoAdmin = new PDO(
        'mysql:host=127.0.0.1;port=3306;dbname=moja_strona;charset=utf8mb4',
        'cmsAdmin',
        'cmsAdminHaslo',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (Throwable $e) {
    error_log('Błąd połączenia PDO (admin): ' .$e->getMessage());
    http_response_code(500);
    exit('Błąd 500: Wewnętrzny błąd serwera.');
}
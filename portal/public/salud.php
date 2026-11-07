<?php
// Comprobación de estado para el panel del laboratorio: sin sesión y sin detalles internos.
declare(strict_types=1);

define('PAC_RAIZ', dirname(__DIR__));

function config(): array
{
    return require PAC_RAIZ . '/config/config.php';
}

require_once PAC_RAIZ . '/config/db.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

try {
    db()->query('SELECT 1');
    echo 'OK';
} catch (Throwable $e) {
    error_log('PAC salud: ' . $e->getMessage());
    http_response_code(503);
    echo 'ERROR';
}

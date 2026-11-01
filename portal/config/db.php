<?php
// Conexión a MariaDB (pacdb) con PDO.
// 127.0.0.1 y no localhost: con localhost, PDO intentaría el socket local,
// que no existe en el contenedor web. Ambos contenedores comparten la red del pod.

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $c = config()['db'];
    $clave = @file_get_contents($c['secreto']);
    if ($clave === false) {
        throw new RuntimeException('No se puede leer el secreto de la base de datos');
    }

    $pdo = new PDO($c['dsn'], $c['usuario'], trim($clave), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,  // sentencias preparadas reales
    ]);
    return $pdo;
}

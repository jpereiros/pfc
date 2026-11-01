<?php
// Cierre de sesión. Solo por POST con token CSRF: un enlace externo
// no puede cerrar la sesión de un empleado.
require_once dirname(__DIR__) . '/includes/arranque.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirigir('/inicio.php');
}
csrf_validar();
if ($u = usuario_actual()) {
    error_log("PAC salida: uid={$u['uid']}");
}
cerrar_sesion();
redirigir('/index.php');

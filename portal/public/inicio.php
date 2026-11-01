<?php
// Panel del empleado. En 4.1 solo comprueba el control de acceso;
// el contenido se completa en 4.4.
require_once dirname(__DIR__) . '/includes/arranque.php';

$usuario = exigir_sesion();
echo 'Sesión iniciada como ' . e($usuario['uid']);

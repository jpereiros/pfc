<?php
// Cancelación de una solicitud pendiente por su propio solicitante.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/solicitudes.php';

$usuario = exigir_sesion();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirigir('/inicio.php');
}
csrf_validar();

try {
    cancelar_solicitud((int) ($_POST['id'] ?? 0), $usuario['uid']);
    flash('ok', 'Solicitud cancelada. Los días vuelven a tu saldo.');
} catch (ReglaException $e) {
    flash('error', $e->getMessage());
}
redirigir('/inicio.php');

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
    $consume = cancelar_solicitud((int) ($_POST['id'] ?? 0), $usuario['uid']);
    flash('ok', $consume ? 'Solicitud cancelada. Los días vuelven a tu saldo de vacaciones.' : 'Solicitud cancelada.');
} catch (ReglaException $e) {
    flash('error', $e->getMessage());
}
redirigir('/inicio.php');

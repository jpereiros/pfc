<?php
// Aprobación o denegación de una solicitud por un gestor.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/solicitudes.php';

$gestor = exigir_gestor();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirigir('/gestion.php');
}
csrf_validar();

try {
    $decision = (string) ($_POST['decision'] ?? '');
    decidir_solicitud((int) ($_POST['id'] ?? 0), $gestor['uid'], $decision, $_POST['comentario'] ?? null);
    flash('ok', $decision === 'aprobada' ? 'Solicitud aprobada.' : 'Solicitud denegada.');
} catch (ReglaException $e) {
    flash('error', $e->getMessage());
}

// Vuelve al listado con los mismos filtros. Solo se admite una cadena de
// consulta sencilla: así no se puede usar para redirigir a otra web.
$volver = (string) ($_POST['volver'] ?? '');
redirigir('/gestion.php' . (preg_match('/^[a-z0-9_=&.%-]*$/i', $volver) && $volver !== '' ? '?' . $volver : ''));

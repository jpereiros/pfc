<?php
// Panel del empleado. En 4.2 muestra el usuario y el rol;
// el contenido se completa en 4.4.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/plantilla.php';

$usuario = exigir_sesion();
cabecera('Inicio');
?>
<p>Sesión iniciada como <strong><?= e($usuario['uid']) ?></strong>
   (<?= $usuario['rol'] === 'gestion' ? 'gestor' : 'empleado' ?>).</p>
<?php
pie();

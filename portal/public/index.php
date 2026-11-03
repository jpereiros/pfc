<?php
// Página de acceso: formulario y autenticación contra FreeIPA.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/auth.php';
require_once PAC_RAIZ . '/includes/empleados.php';
require_once PAC_RAIZ . '/includes/plantilla.php';

if (usuario_actual() !== null) {
    redirigir('/inicio.php');
}

$error = '';
$uid = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validar();
    $uid = strtolower(trim((string) ($_POST['usuario'] ?? '')));
    $clave = (string) ($_POST['clave'] ?? '');
    $ip = $_SERVER['REMOTE_ADDR'] ?? '-';

    $r = autenticar($uid, $clave);

    if ($r['ok'] && !registrar_acceso($r)) {
        $r = ['ok' => false, 'motivo' => 'sin_rol'];   // desactivado en el portal
    }

    if ($r['ok']) {
        // Identificador de sesión nuevo tras autenticarse (fijación de sesión).
        session_regenerate_id(true);
        $_SESSION = [
            'uid'              => $r['uid'],
            'nombre'           => $r['nombre'],
            'rol'              => $r['rol'],
            'ultima_actividad' => time(),
        ];
        error_log("PAC acceso: uid={$r['uid']} rol={$r['rol']} resultado=ok ip=$ip");
        redirigir('/inicio.php');
    }

    // El uid solo se registra si tiene un formato válido (evita inyectar líneas en el log).
    $uid_log = preg_match(PAC_UID_VALIDO, $uid) ? $uid : '(formato no válido)';
    error_log("PAC acceso: uid=$uid_log resultado={$r['motivo']} ip=$ip");
    $error = mensaje_fallo($r['motivo']);
}

cabecera('Acceso');
?>
<?php if (isset($_GET['caducada'])): ?>
<p class="aviso">La sesión se ha cerrado por inactividad.</p>
<?php endif; ?>
<?php if (isset($_GET['desactivado'])): ?>
<p class="aviso">Tu acceso al portal se ha desactivado. Contacta con un gestor.</p>
<?php endif; ?>
<?php if ($error): ?>
<p class="error"><?= e($error) ?></p>
<?php endif; ?>
<form method="post" action="/index.php" class="formulario">
    <?= csrf_campo() ?>
    <label for="usuario">Usuario del dominio</label>
    <input type="text" id="usuario" name="usuario" value="<?= e($uid) ?>"
           placeholder="nombre.apellido" autocomplete="username" required autofocus>
    <label for="clave">Contraseña</label>
    <input type="password" id="clave" name="clave" autocomplete="current-password" required>
    <button type="submit">Entrar</button>
</form>
<?php
pie();

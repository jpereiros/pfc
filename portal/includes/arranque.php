<?php
// Arranque común: lo incluyen todas las páginas de public/.
// Configuración, base de datos, sesión, control de acceso, CSRF y escapado.
declare(strict_types=1);

define('PAC_RAIZ', dirname(__DIR__));

function config(): array
{
    static $config = null;
    return $config ??= require PAC_RAIZ . '/config/config.php';
}

require_once PAC_RAIZ . '/config/db.php';

// Error de una regla del portal: su mensaje se muestra tal cual al usuario.
class ReglaException extends RuntimeException {}

// Cualquier error no controlado se registra y el usuario solo ve un mensaje
// genérico: nunca rutas, consultas ni detalles internos.
set_exception_handler(function (Throwable $e): void {
    error_log('PAC: ' . $e->getMessage() . ' en ' . $e->getFile() . ':' . $e->getLine());
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        http_response_code(500);
    }
    echo 'Se ha producido un error interno. Inténtalo de nuevo más tarde.';
});

// Sesión. Las opciones de la cookie (Secure, HttpOnly, SameSite=Strict) y el
// modo estricto están en php.ini (Fase 3). En la línea de comandos no hay
// sesión: así se pueden lanzar comprobaciones con php -r.
if (PHP_SAPI !== 'cli') {
    session_start();
    caducar_por_inactividad();
}

function caducar_por_inactividad(): void
{
    if (!isset($_SESSION['uid'])) {
        return;
    }
    $limite = config()['portal']['sesion_inactividad'];
    if (time() - ($_SESSION['ultima_actividad'] ?? 0) > $limite) {
        cerrar_sesion();
        redirigir('/index.php?caducada=1');
    }
    $_SESSION['ultima_actividad'] = time();
}

function cerrar_sesion(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 3600,
            'path'     => $p['path'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'],
        ]);
    }
    session_destroy();
}

function redirigir(string $ruta): never
{
    header('Location: ' . $ruta);
    exit;
}

// Control de acceso -------------------------------------------------------

function usuario_actual(): ?array
{
    return isset($_SESSION['uid'])
        ? ['uid' => $_SESSION['uid'], 'nombre' => $_SESSION['nombre'], 'rol' => $_SESSION['rol']]
        : null;
}

function es_gestor(): bool
{
    return ($_SESSION['rol'] ?? '') === 'gestion';
}

// Página solo para usuarios con sesión. Las páginas con datos personales
// no se guardan en la caché del navegador.
function exigir_sesion(): array
{
    $usuario = usuario_actual();
    if ($usuario === null) {
        redirigir('/index.php');
    }
    // Un empleado desactivado por un gestor pierde el acceso en su siguiente
    // clic, sin esperar a que caduque la sesión.
    $activo = db()->prepare('SELECT activo FROM empleados WHERE uid = ?');
    $activo->execute([$usuario['uid']]);
    if (!$activo->fetchColumn()) {
        error_log("PAC acceso: uid={$usuario['uid']} resultado=desactivado sesion=cerrada");
        cerrar_sesion();
        redirigir('/index.php?desactivado=1');
    }
    header('Cache-Control: no-store');
    return $usuario;
}

// Página solo para gestores. El rol se comprueba siempre en el servidor:
// ocultar un enlace no basta.
function exigir_gestor(): array
{
    $usuario = exigir_sesion();
    if (!es_gestor()) {
        pagina_error(403, 'Acceso no autorizado', 'No tienes permiso para ver esta página.');
    }
    return $usuario;
}

// CSRF: cada formulario que cambia datos lleva un token ligado a la sesión ---

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf_campo(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_validar(): void
{
    if (!hash_equals(csrf_token(), (string) ($_POST['csrf'] ?? ''))) {
        pagina_error(400, 'Solicitud no válida', 'El formulario ha caducado o no es válido. Vuelve a cargar la página e inténtalo de nuevo.');
    }
}

// Mensajes para la página siguiente (tras una redirección) ---------------

function flash(string $tipo, string $texto): void
{
    $_SESSION['flash'][] = ['tipo' => $tipo, 'texto' => $texto];
}

function flashes(): array
{
    $m = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $m;
}

// Página de error con la plantilla del portal.
function pagina_error(int $codigo, string $titulo, string $texto): never
{
    http_response_code($codigo);
    require_once PAC_RAIZ . '/includes/plantilla.php';
    cabecera($titulo);
    echo '<p>' . e($texto) . '</p><p><a href="/inicio.php">Volver al inicio</a></p>';
    pie();
    exit;
}

// Escapado de toda salida HTML --------------------------------------------

function e(?string $texto): string
{
    return htmlspecialchars((string) $texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

<?php
// Autenticación contra FreeIPA por LDAPS con las credenciales del propio
// empleado (sin cuenta de servicio). Con esa misma conexión se leen sus datos
// y sus grupos, de los que sale el rol en el portal.

// Formato de los usuarios del dominio: nombre.apellido en minúsculas.
// Se valida antes de construir el DN: así no llegan al servidor caracteres
// que puedan alterar la consulta (inyección LDAP).
const PAC_UID_VALIDO = '/^[a-z0-9][a-z0-9._-]{0,63}$/';

/**
 * Devuelve ['ok' => true, 'uid', 'nombre', 'apellidos', 'email', 'rol']
 * o ['ok' => false, 'motivo' => credenciales|caducada|bloqueada|sin_rol|sin_correo|servicio].
 */
function autenticar(string $uid, string $clave): array
{
    $cfg = config()['ldap'];

    // Una contraseña vacía haría un bind anónimo, que algunos servidores
    // aceptan como válido. Se rechaza antes de contactar con FreeIPA.
    if (!preg_match(PAC_UID_VALIDO, $uid) || $clave === '') {
        return ['ok' => false, 'motivo' => 'credenciales'];
    }

    $ldap = ldap_connect($cfg['uri']);
    if ($ldap === false) {
        return ['ok' => false, 'motivo' => 'servicio'];
    }
    ldap_set_option($ldap, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($ldap, LDAP_OPT_REFERRALS, 0);
    ldap_set_option($ldap, LDAP_OPT_NETWORK_TIMEOUT, $cfg['timeout']);
    // La CA de FreeIPA y TLS_REQCERT demand vienen de /etc/ldap/ldap.conf (Fase 3):
    // si el certificado de core.pac.internal no es válido, la conexión no se establece.

    $dn = 'uid=' . ldap_escape($uid, '', LDAP_ESCAPE_DN) . ',' . $cfg['base_usuarios'];

    if (!@ldap_bind($ldap, $dn, $clave)) {
        $motivo = motivo_fallo_bind($ldap);
        ldap_unbind($ldap);
        return ['ok' => false, 'motivo' => $motivo];
    }

    // Lectura de la propia entrada con la sesión del empleado.
    $res = @ldap_read($ldap, $dn, '(objectClass=*)', ['uid', 'givenName', 'sn', 'mail', 'memberOf']);
    $entradas = $res ? ldap_get_entries($ldap, $res) : ['count' => 0];
    ldap_unbind($ldap);
    if ($entradas['count'] !== 1) {
        return ['ok' => false, 'motivo' => 'servicio'];
    }
    $e = $entradas[0];

    $grupos = $e['memberof'] ?? [];
    unset($grupos['count']);
    $rol = rol_desde_grupos($grupos);
    if ($rol === null) {
        return ['ok' => false, 'motivo' => 'sin_rol'];
    }
    if (empty($e['mail'][0])) {
        return ['ok' => false, 'motivo' => 'sin_correo'];
    }

    return [
        'ok'        => true,
        'uid'       => $e['uid'][0],
        'nombre'    => $e['givenname'][0] ?? $e['uid'][0],
        'apellidos' => $e['sn'][0] ?? '',
        'email'     => $e['mail'][0],
        'rol'       => $rol,
    ];
}

// Traduce el error del bind a un motivo. Respuestas de FreeIPA comprobadas:
//   - contraseña errónea o usuario inexistente: 49 (Invalid credentials)
//   - contraseña caducada: 49, con el diagnóstico "Password is expired."
//   - cuenta bloqueada: 53 (Server is unwilling to perform),
//     con el diagnóstico "Too many failed logins."
function motivo_fallo_bind($ldap): string
{
    $codigo = ldap_errno($ldap);
    $diag = '';
    ldap_get_option($ldap, LDAP_OPT_DIAGNOSTIC_MESSAGE, $diag);

    if ($codigo === -1 || $codigo === 81) {               // sin conexión o fallo TLS
        return 'servicio';
    }
    if (stripos((string) $diag, 'expired') !== false) {
        return 'caducada';
    }
    if ($codigo === 53 || stripos((string) $diag, 'too many failed') !== false) {
        return 'bloqueada';
    }
    return 'credenciales';
}

// El rol sale de los grupos de FreeIPA. memberOf incluye también otros grupos
// (ipausers) y reglas HBAC: solo cuentan pac-gestion y pac-usuarios.
// Un miembro de pac-gestion es gestor aunque no esté en pac-usuarios.
function rol_desde_grupos(array $memberOf): ?string
{
    $cfg = config()['ldap'];
    $dn = fn(string $cn): string => strtolower("cn=$cn," . $cfg['base_grupos']);
    $grupos = array_map('strtolower', $memberOf);

    if (in_array($dn($cfg['grupo_gestion']), $grupos, true)) {
        return 'gestion';
    }
    if (in_array($dn($cfg['grupo_usuarios']), $grupos, true)) {
        return 'usuarios';
    }
    return null;
}

// Mensajes para el usuario. Credenciales erróneas y usuario inexistente dan el mismo
// mensaje; el de cuenta bloqueada solo puede salir con una cuenta que exista.
function mensaje_fallo(string $motivo): string
{
    return match ($motivo) {
        'caducada'   => 'Tu contraseña ha caducado. Cámbiala antes de acceder al portal (consola de FreeIPA o kinit en un equipo del dominio).',
        'bloqueada'  => 'La cuenta está bloqueada temporalmente por demasiados intentos fallidos. Inténtalo de nuevo en unos minutos.',
        'sin_rol'    => 'Tu usuario no tiene acceso al portal. Contacta con un gestor.',
        'sin_correo' => 'Tu usuario no tiene correo electrónico en el directorio. Contacta con un gestor.',
        'servicio'   => 'El servicio de autenticación no está disponible. Inténtalo más tarde.',
        default      => 'Usuario o contraseña incorrectos.',
    };
}

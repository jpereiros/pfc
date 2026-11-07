<?php
// Alta automática del empleado y saldo del año en curso.
require_once PAC_RAIZ . '/includes/notificar.php';

// Se llama en cada acceso correcto. La primera vez da de alta al empleado con
// los datos de FreeIPA; las siguientes, los actualiza (por ejemplo, un cambio
// de apellido, de correo o de grupo hecho en el directorio).
// Devuelve false si el empleado está desactivado en el portal.
function registrar_acceso(array $datos): bool
{
    $db = db();
    $db->beginTransaction();

    $db->prepare(
        'INSERT INTO empleados (uid, nombre, apellidos, email, rol)
         VALUES (:uid, :nombre, :apellidos, :email, :rol)
         ON DUPLICATE KEY UPDATE nombre = VALUES(nombre),
                                 apellidos = VALUES(apellidos),
                                 email = VALUES(email),
                                 rol = VALUES(rol)'
    )->execute([
        'uid'       => $datos['uid'],
        'nombre'    => $datos['nombre'],
        'apellidos' => $datos['apellidos'],
        'email'     => $datos['email'],
        'rol'       => $datos['rol'],
    ]);

    $consulta = $db->prepare('SELECT activo FROM empleados WHERE uid = ?');
    $consulta->execute([$datos['uid']]);
    $activo = (bool) $consulta->fetchColumn();

    if ($activo) {
        crear_saldo_si_falta($datos['uid'], (int) date('Y'));
    }

    $db->commit();
    return $activo;
}

// Días que el empleado arrastra al año indicado: los que no disfrutó el anterior.
// Se toman de v_saldo_vacaciones: pasada la fecha límite de ese año, "disponibles"
// son justo sus días propios sin gastar (el arrastre antiguo ya ha caducado).
function arrastre_previsto(string $uid, int $anio): int
{
    $c = db()->prepare('SELECT GREATEST(disponibles, 0) FROM v_saldo_vacaciones WHERE uid = ? AND anio = ?');
    $c->execute([$uid, $anio - 1]);
    return (int) $c->fetchColumn();
}

// El arrastre se calcula al crear el saldo. Lo que un año ya terminado recupere
// después (festivo validado, vacaciones denegadas) se suma al saldo del año siguiente.
// Mientras el año sigue abierto no se suma: esos días aún se pueden usar en él.
function sumar_al_arrastre(string $uid, int $anio, int $dias): void
{
    db()->prepare('UPDATE saldos SET dias_arrastrados = dias_arrastrados + ?
                   WHERE uid = ? AND anio = ? AND anio <= YEAR(CURRENT_DATE)')
        ->execute([$dias, $uid, $anio + 1]);
}

// Saldo del año indicado, solo si el empleado todavía no lo tiene y el año
// existe en ejercicios. Días asignados: los del convenio (24 laborables).
// Las altas a mitad de año no se prorratean: el gestor ajusta el saldo.
function crear_saldo_si_falta(string $uid, int $anio): void
{
    db()->prepare(
        'INSERT INTO saldos (uid, anio, dias_asignados, dias_arrastrados)
         SELECT :uid, e.anio, :dias, :arrastre
         FROM ejercicios e
         WHERE e.anio = :anio
           AND NOT EXISTS (SELECT 1 FROM saldos s WHERE s.uid = :uid3 AND s.anio = e.anio)'
    )->execute([
        'uid'  => $uid,
        'uid3' => $uid,
        'anio' => $anio,
        'dias' => config()['portal']['saldo_inicial'],
        'arrastre' => arrastre_previsto($uid, $anio),
    ]);
}

// Cambios que hace un gestor en un empleado: grupo de turno, acceso al
// portal y saldo de un año. Si el saldo baja por debajo de lo ya solicitado,
// se deshace todo: un saldo disponible negativo no tiene sentido.
function actualizar_empleado(string $uid, string $gestor, ?int $grupo, bool $activo,
                             int $anio, int $asignados, int $arrastrados): void
{
    if ($uid === $gestor && !$activo) {
        throw new ReglaException('No puedes desactivar tu propio acceso.');
    }
    if ($asignados < 0 || $asignados > 366 || $arrastrados < 0 || $arrastrados > 366) {
        throw new ReglaException('Los días deben estar entre 0 y 366.');
    }

    en_transaccion(function (PDO $db) use ($uid, $grupo, $activo, $anio, $asignados, $arrastrados): void {
        // El arrastre de un año no se conoce hasta que termina el anterior: un saldo
        // creado antes lo dejaría fijo aunque el empleado siga gastando o recuperando días.
        // Misma fuente de fecha que sumar_al_arrastre.
        if ($anio > (int) $db->query('SELECT YEAR(CURRENT_DATE)')->fetchColumn()) {
            throw new ReglaException("El saldo de $anio se crea a partir del 1 de enero de $anio.");
        }
        $db->prepare('UPDATE empleados SET id_grupo_turno = ?, activo = ? WHERE uid = ?')
           ->execute([$grupo, (int) $activo, $uid]);

        $existe = $db->prepare('SELECT COUNT(*) FROM ejercicios WHERE anio = ?');
        $existe->execute([$anio]);
        if ((int) $existe->fetchColumn() === 0) {
            throw new ReglaException("El ejercicio $anio no existe.");
        }
        $db->prepare('INSERT INTO saldos (uid, anio, dias_asignados, dias_arrastrados) VALUES (?, ?, ?, ?)
                      ON DUPLICATE KEY UPDATE dias_asignados = VALUES(dias_asignados),
                                              dias_arrastrados = VALUES(dias_arrastrados)')
           ->execute([$uid, $anio, $asignados, $arrastrados]);

        // Se comprueban por separado los días propios y el arrastre: el arrastre vigente
        // tapaba hasta la fecha límite un saldo propio negativo, y un arrastre por debajo
        // de lo ya usado dejaba un arrastre vigente negativo que crear_solicitud regalaba.
        $disp = $db->prepare('SELECT disponibles - arrastre_vigente AS propios, reservados_arrastre
                              FROM v_saldo_vacaciones WHERE uid = ? AND anio = ?');
        $disp->execute([$uid, $anio]);
        $s = $disp->fetch();
        if ($arrastrados < (int) $s['reservados_arrastre']) {
            throw new ReglaException("El empleado ya tiene {$s['reservados_arrastre']} días solicitados del arrastre: no puede quedar por debajo.");
        }
        if ((int) $s['propios'] < 0) {
            throw new ReglaException("Con ese saldo, al empleado le quedarían {$s['propios']} días propios: ya tiene más días solicitados.");
        }
    });
    error_log("PAC gestion: gestor=$gestor empleado=$uid grupo=" . ($grupo ?? 'ninguno')
        . " activo=" . (int) $activo . " saldo $anio=$asignados+$arrastrados");
}

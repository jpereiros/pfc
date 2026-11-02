<?php
// Alta automática del empleado y saldo del año en curso.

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

// Saldo del año indicado, solo si el empleado todavía no lo tiene y el año
// existe en ejercicios. Días asignados: los del convenio (24 laborables).
// Días arrastrados: los que no disfrutó el año anterior. Se toman de
// v_saldo_vacaciones: pasada la fecha límite de ese año, "disponibles" son
// justo sus días propios sin gastar (el arrastre antiguo ya ha caducado).
// Las altas a mitad de año no se prorratean: el gestor ajusta el saldo.
function crear_saldo_si_falta(string $uid, int $anio): void
{
    db()->prepare(
        'INSERT INTO saldos (uid, anio, dias_asignados, dias_arrastrados)
         SELECT :uid, e.anio, :dias,
                COALESCE((SELECT GREATEST(v.disponibles, 0)
                          FROM v_saldo_vacaciones v
                          WHERE v.uid = :uid2 AND v.anio = e.anio - 1), 0)
         FROM ejercicios e
         WHERE e.anio = :anio
           AND NOT EXISTS (SELECT 1 FROM saldos s WHERE s.uid = :uid3 AND s.anio = e.anio)'
    )->execute([
        'uid'  => $uid,
        'uid2' => $uid,
        'uid3' => $uid,
        'anio' => $anio,
        'dias' => config()['portal']['saldo_inicial'],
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

    $db = db();
    $db->beginTransaction();
    try {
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

        $disp = $db->prepare('SELECT disponibles FROM v_saldo_vacaciones WHERE uid = ? AND anio = ?');
        $disp->execute([$uid, $anio]);
        $d = (int) $disp->fetchColumn();
        if ($d < 0) {
            throw new ReglaException("Con ese saldo, al empleado le quedarían $d días: ya tiene más días solicitados.");
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    error_log("PAC gestión: gestor=$gestor empleado=$uid grupo=" . ($grupo ?? 'ninguno')
        . " activo=" . (int) $activo . " saldo $anio=$asignados+$arrastrados");
}

<?php
// Alta automática del empleado y saldo del año en curso.

// Se llama en cada acceso correcto. La primera vez da de alta al empleado con
// los datos de FreeIPA; las siguientes, los actualiza (por ejemplo, un cambio
// de apellido o de correo hecho en el directorio).
// Devuelve false si el empleado está desactivado en el portal.
function registrar_acceso(array $datos): bool
{
    $db = db();
    $db->beginTransaction();

    $db->prepare(
        'INSERT INTO empleados (uid, nombre, apellidos, email)
         VALUES (:uid, :nombre, :apellidos, :email)
         ON DUPLICATE KEY UPDATE nombre = VALUES(nombre),
                                 apellidos = VALUES(apellidos),
                                 email = VALUES(email)'
    )->execute([
        'uid'       => $datos['uid'],
        'nombre'    => $datos['nombre'],
        'apellidos' => $datos['apellidos'],
        'email'     => $datos['email'],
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

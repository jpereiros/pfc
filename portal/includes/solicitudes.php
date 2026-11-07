<?php
// Reglas de negocio de las solicitudes de ausencia y sus cambios de estado.
// Cada operación se ejecuta en una transacción: la solicitud y su línea de
// historial se guardan juntas o no se guarda ninguna.
require_once PAC_RAIZ . '/includes/calendario.php';
require_once PAC_RAIZ . '/includes/empleados.php';
require_once PAC_RAIZ . '/includes/notificar.php';

/**
 * Crea una solicitud en estado pendiente y devuelve su id.
 *   $dias_turno            : días de turno afectados (solo 24x7 en tipos laborables)
 *   $dias_turno_antes_lim  : de ellos, cuántos caen antes de la fecha límite del
 *                            arrastre (solo 24x7, vacaciones que cruzan esa fecha)
 * Lanza ReglaException con un mensaje para el usuario si no se cumple una regla.
 */
function crear_solicitud(string $uid, string $codigo_tipo, string $inicio, string $fin,
                         ?string $motivo, ?int $dias_turno = null, ?int $dias_turno_antes_lim = null): int
{
    $ini = fecha_valida($inicio);
    $ffin = fecha_valida($fin);
    if (!$ini || !$ffin) {
        throw new ReglaException('Las fechas no son válidas.');
    }
    if ($ffin < $ini) {
        throw new ReglaException('La fecha de fin no puede ser anterior a la de inicio.');
    }
    if ($ini->format('Y') !== $ffin->format('Y')) {
        throw new ReglaException('Una solicitud no puede cruzar de un año a otro: divídela en dos.');
    }
    $anio = (int) $ini->format('Y');
    $motivo = trim((string) $motivo);
    if (mb_strlen($motivo) > 255) {
        throw new ReglaException('El motivo no puede superar los 255 caracteres.');
    }

    return en_transaccion(function (PDO $db) use ($uid, $codigo_tipo, $ini, $ffin, $anio, $motivo,
                                                   $dias_turno, $dias_turno_antes_lim): int {
        $tipo = $db->prepare('SELECT id_tipo, codigo, nombre, consume_saldo, computo
                              FROM tipos_ausencia WHERE codigo = ? AND activo = 1');
        $tipo->execute([$codigo_tipo]);
        $tipo = $tipo->fetch() ?: throw new ReglaException('Tipo de ausencia no válido.');

        // Solo las bajas médicas pueden registrarse con fechas ya pasadas.
        // PAC_HOY solo lo define pruebas/reglas.php, que se ejecuta con fecha fija.
        $hoy = new DateTimeImmutable(defined('PAC_HOY') ? PAC_HOY : 'today');
        if ($tipo['codigo'] !== 'baja_medica' && $ini < $hoy) {
            throw new ReglaException('Solo las bajas médicas pueden empezar en una fecha pasada.');
        }

        // Bloqueo de la fila del empleado: dos solicitudes simultáneas del mismo
        // empleado se procesan una detrás de otra, así que ninguna puede saltarse
        // la comprobación de solapes o de saldo de la otra.
        $emp = $db->prepare('SELECT e.uid, g.calendario
                             FROM empleados e LEFT JOIN grupos_turno g USING (id_grupo_turno)
                             WHERE e.uid = ? AND e.activo = 1 FOR UPDATE');
        $emp->execute([$uid]);
        $emp = $emp->fetch() ?: throw new ReglaException('Empleado no válido.');

        // Solapes con solicitudes activas del mismo empleado.
        $sol = $db->prepare("SELECT COUNT(*) FROM solicitudes
                             WHERE uid = ? AND estado IN ('pendiente', 'aprobada')
                               AND fecha_inicio <= ? AND fecha_fin >= ?");
        $sol->execute([$uid, $ffin->format('Y-m-d'), $ini->format('Y-m-d')]);
        if ((int) $sol->fetchColumn() > 0) {
            throw new ReglaException('Ya tienes una solicitud pendiente o aprobada que coincide con esas fechas.');
        }

        $dias = dias_computables($ini, $ffin, $tipo['computo'], $emp['calendario'], $dias_turno);
        if ($dias < 1) {
            throw new ReglaException('El periodo no incluye ningún día laborable.');
        }

        $arrastre = 0;
        if ($tipo['consume_saldo']) {
            $s = $db->prepare('SELECT disponibles, arrastre_vigente, fecha_limite_arrastre
                               FROM v_saldo_vacaciones WHERE uid = ? AND anio = ?');
            $s->execute([$uid, $anio]);
            $s = $s->fetch() ?: throw new ReglaException($anio > (int) $hoy->format('Y')
                ? "Las vacaciones de $anio se pueden solicitar a partir del 1 de enero de $anio."
                : "No tienes saldo de vacaciones asignado para $anio.");

            $arrastre = calcular_arrastre($ini, $ffin, $dias, (int) $s['arrastre_vigente'],
                                          new DateTimeImmutable($s['fecha_limite_arrastre']),
                                          $tipo['computo'], $emp['calendario'], $dias_turno_antes_lim);

            // Los días que no salen del arrastre se descuentan de los días propios
            // del año. El arrastre vigente no sirve para días posteriores a su
            // fecha límite, aunque hoy figure en el saldo disponible.
            $propios = (int) $s['disponibles'] - (int) $s['arrastre_vigente'];
            if ($dias - $arrastre > $propios) {
                throw new ReglaException("Saldo insuficiente: solicitas $dias días y para esas fechas "
                    . "tienes " . ($propios + $arrastre) . " disponibles.");
            }
        }

        $db->prepare('INSERT INTO solicitudes (uid, id_tipo, fecha_inicio, fecha_fin, dias, dias_arrastre, motivo)
                      VALUES (?, ?, ?, ?, ?, ?, ?)')
           ->execute([$uid, $tipo['id_tipo'], $ini->format('Y-m-d'), $ffin->format('Y-m-d'),
                      $dias, $arrastre, $motivo === '' ? null : $motivo]);
        $id = (int) $db->lastInsertId();

        registrar_historial($id, null, 'pendiente', $uid, null);
        notificar('solicitud_creada', 'gestores', ['id' => $id, 'uid' => $uid]);
        return $id;
    });
}

// Días que salen del arrastre: solo los de la solicitud anteriores (o iguales)
// a la fecha límite, y como mucho el arrastre que queda vigente.
function calcular_arrastre(DateTimeImmutable $ini, DateTimeImmutable $fin, int $dias,
                           int $vigente, DateTimeImmutable $limite, string $computo,
                           ?string $calendario, ?int $antes_lim_turno): int
{
    if ($vigente <= 0 || $ini > $limite) {
        return 0;
    }
    if ($fin <= $limite) {
        $antes = $dias;                              // toda la solicitud antes del límite
    } elseif ($calendario === 'cuadrante' && $computo === 'laborables') {
        // 24x7 que cruza el límite: el empleado indica cuántos de sus días caen antes.
        if ($antes_lim_turno === null || $antes_lim_turno < 0 || $antes_lim_turno > $dias) {
            throw new ReglaException('La solicitud cruza la fecha límite del arrastre ('
                . $limite->format('d/m/Y') . "): indica cuántos de tus días de turno caen antes (de 0 a $dias).");
        }
        $antes = $antes_lim_turno;
    } else {
        $antes = $computo === 'naturales'
            ? dias_naturales($ini, $limite)
            : dias_lunes_viernes($ini, $limite);
    }
    return min($vigente, $antes);
}

function registrar_historial(int $id, ?string $anterior, string $nuevo, string $actor, ?string $comentario): void
{
    db()->prepare('INSERT INTO historial_solicitudes (id_solicitud, estado_anterior, estado_nuevo, uid_actor, comentario)
                   VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, $anterior, $nuevo, $actor, $comentario]);
}

// Lee y bloquea una solicitud pendiente para cambiar su estado.
function solicitud_pendiente(PDO $db, int $id): array
{
    $s = $db->prepare('SELECT s.id_solicitud, s.uid, s.estado, s.anio, s.dias, s.dias_arrastre, t.consume_saldo
                       FROM solicitudes s JOIN tipos_ausencia t USING (id_tipo)
                       WHERE s.id_solicitud = ? FOR UPDATE');
    $s->execute([$id]);
    $s = $s->fetch() ?: throw new ReglaException('La solicitud no existe.');
    if ($s['estado'] !== 'pendiente') {
        throw new ReglaException("La solicitud ya está {$s['estado']}.");
    }
    return $s;
}

// Los días de unas vacaciones denegadas o canceladas vuelven solos al saldo de su
// año. Si ese año ya terminó, pasan al arrastre del siguiente. Los que salían del
// arrastre anterior no vuelven: ese arrastre ya ha caducado.
function devolver_dias(array $s): void
{
    if ($s['consume_saldo']) {
        sumar_al_arrastre($s['uid'], (int) $s['anio'], $s['dias'] - $s['dias_arrastre']);
    }
}

// El empleado cancela una solicitud suya que aún está pendiente.
// Devuelve true si el tipo consumía saldo (los días vuelven al saldo).
function cancelar_solicitud(int $id, string $uid): bool
{
    return en_transaccion(function (PDO $db) use ($id, $uid): bool {
        $s = solicitud_pendiente($db, $id);
        if ($s['uid'] !== $uid) {
            throw new ReglaException('Solo puedes cancelar tus propias solicitudes.');
        }
        $db->prepare("UPDATE solicitudes SET estado = 'cancelada' WHERE id_solicitud = ?")->execute([$id]);
        registrar_historial($id, 'pendiente', 'cancelada', $uid, null);
        devolver_dias($s);
        return (bool) $s['consume_saldo'];
    });
}

// Un gestor aprueba o deniega una solicitud pendiente. Denegar exige un motivo.
// Un gestor puede decidir sus propias solicitudes; queda registrado en el historial
// y el informe por empleado lo señala.
function decidir_solicitud(int $id, string $gestor, string $decision, ?string $comentario): void
{
    if (!in_array($decision, ['aprobada', 'denegada'], true)) {
        throw new ReglaException('Decisión no válida.');
    }
    $comentario = trim((string) $comentario);
    if ($decision === 'denegada' && $comentario === '') {
        throw new ReglaException('Indica el motivo de la denegación.');
    }
    if (mb_strlen($comentario) > 255) {
        throw new ReglaException('El comentario no puede superar los 255 caracteres.');
    }
    en_transaccion(function (PDO $db) use ($id, $gestor, $decision, $comentario): void {
        $s = solicitud_pendiente($db, $id);
        $db->prepare('UPDATE solicitudes SET estado = ? WHERE id_solicitud = ?')->execute([$decision, $id]);
        registrar_historial($id, 'pendiente', $decision, $gestor, $comentario === '' ? null : $comentario);
        if ($decision === 'denegada') {
            devolver_dias($s);
        }
        notificar('solicitud_' . $decision, $s['uid'], ['id' => $id, 'gestor' => $gestor, 'comentario' => $comentario]);
    });
}

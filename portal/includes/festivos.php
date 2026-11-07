<?php
// Festivos trabajados: los declara el empleado y los valida un gestor.
// Cada festivo validado suma un día al saldo del año del festivo.
require_once PAC_RAIZ . '/includes/empleados.php';
require_once PAC_RAIZ . '/includes/notificar.php';

// Un festivo (alias f) se puede declarar y validar durante su año y, si es del año
// anterior, hasta la fecha límite del arrastre: después el día ya no se podría usar.
const FESTIVO_EN_PLAZO = '(YEAR(f.fecha) = YEAR(CURRENT_DATE)
     OR CURRENT_DATE <= (SELECT ej.fecha_limite_arrastre FROM ejercicios ej WHERE ej.anio = YEAR(f.fecha) + 1))';

// Festivos que el empleado puede declarar: ya pasados (o de hoy), dentro de
// plazo y que todavía no ha declarado.
function festivos_declarables(string $uid): array
{
    $c = db()->prepare(
        'SELECT f.id_festivo, f.fecha, f.descripcion
         FROM festivos f
         WHERE f.activo = 1
           AND f.fecha <= CURRENT_DATE
           AND ' . FESTIVO_EN_PLAZO . '
           AND NOT EXISTS (SELECT 1 FROM festivos_trabajados ft
                           WHERE ft.uid = ? AND ft.id_festivo = f.id_festivo)
         ORDER BY f.fecha DESC'
    );
    $c->execute([$uid]);
    return $c->fetchAll();
}

function declarar_festivo(string $uid, int $id_festivo): void
{
    $validos = array_column(festivos_declarables($uid), 'fecha', 'id_festivo');
    if (!isset($validos[$id_festivo])) {
        throw new ReglaException('Ese festivo no se puede declarar: no existe, aún no ha pasado o ya lo has declarado.');
    }
    db()->prepare('INSERT INTO festivos_trabajados (uid, id_festivo) VALUES (?, ?)')
        ->execute([$uid, $id_festivo]);
    notificar('festivo_declarado', 'gestores', ['uid' => $uid, 'fecha' => $validos[$id_festivo]]);
}

// Un gestor valida o rechaza un festivo trabajado pendiente.
// Nadie valida sus propios festivos: lo impide también la base de datos
// (ck_ft_no_autovalidacion). Rechazar exige un motivo.
function validar_festivo(int $id, string $gestor, string $decision, ?string $comentario): void
{
    if (!in_array($decision, ['validado', 'rechazado'], true)) {
        throw new ReglaException('Decisión no válida.');
    }
    $comentario = trim((string) $comentario);
    if ($decision === 'rechazado' && $comentario === '') {
        throw new ReglaException('Indica el motivo del rechazo.');
    }
    if (mb_strlen($comentario) > 255) {
        throw new ReglaException('El comentario no puede superar los 255 caracteres.');
    }

    en_transaccion(function (PDO $db) use ($id, $gestor, $decision, $comentario): void {
        $f = $db->prepare('SELECT ft.uid, ft.estado, f.fecha, ' . FESTIVO_EN_PLAZO . ' AS en_plazo
                           FROM festivos_trabajados ft
                           JOIN festivos f USING (id_festivo)
                           WHERE ft.id_festivo_trabajado = ? FOR UPDATE');
        $f->execute([$id]);
        $f = $f->fetch() ?: throw new ReglaException('La declaración no existe.');
        if ($f['estado'] !== 'pendiente') {
            throw new ReglaException("La declaración ya está {$f['estado']}.");
        }
        if ($f['uid'] === $gestor) {
            throw new ReglaException('No puedes validar tus propios festivos trabajados.');
        }
        if ($decision === 'validado' && !$f['en_plazo']) {
            throw new ReglaException('Ha pasado la fecha límite del arrastre: ese festivo ya no suma días. Solo se puede rechazar.');
        }
        $db->prepare('UPDATE festivos_trabajados
                      SET estado = ?, validado_por = ?, fecha_validacion = NOW(), comentario = ?
                      WHERE id_festivo_trabajado = ?')
           ->execute([$decision, $gestor, $comentario === '' ? null : $comentario, $id]);
        if ($decision === 'validado') {
            sumar_al_arrastre($f['uid'], (int) substr($f['fecha'], 0, 4), 1);
        }
        notificar('festivo_' . $decision, $f['uid'], ['fecha' => $f['fecha'], 'gestor' => $gestor, 'comentario' => $comentario]);
    });
}

<?php
// Festivos trabajados: los declara el empleado y los valida un gestor.
// Cada festivo validado suma un día al saldo del año del festivo.
require_once PAC_RAIZ . '/includes/empleados.php';
require_once PAC_RAIZ . '/includes/notificar.php';

// Festivos que el empleado puede declarar: ya pasados (o de hoy), del año
// en curso o del anterior, y que todavía no ha declarado.
function festivos_declarables(string $uid): array
{
    $c = db()->prepare(
        'SELECT f.id_festivo, f.fecha, f.descripcion
         FROM festivos f
         WHERE f.activo = 1
           AND f.fecha <= CURRENT_DATE
           AND YEAR(f.fecha) >= YEAR(CURRENT_DATE) - 1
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
        $f = $db->prepare('SELECT ft.uid, ft.estado, f.fecha FROM festivos_trabajados ft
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

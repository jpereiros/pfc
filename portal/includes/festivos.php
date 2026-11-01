<?php
// Festivos trabajados: los declara el empleado y los valida un gestor.
// Cada festivo validado suma un día al saldo del año del festivo.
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

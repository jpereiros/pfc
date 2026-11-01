<?php
// Panel del empleado: saldo, solicitudes y festivos trabajados.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/plantilla.php';

$usuario = exigir_sesion();
$db = db();

$saldos = $db->prepare('SELECT anio, asignados, arrastrados, fecha_limite_arrastre, compensados,
                               reservados, arrastre_vigente, disponibles
                        FROM v_saldo_vacaciones
                        WHERE uid = ? AND anio >= YEAR(CURRENT_DATE)
                        ORDER BY anio');
$saldos->execute([$usuario['uid']]);

// Solicitudes con la última decisión (quién y comentario), si la hay.
$solicitudes = $db->prepare(
    "SELECT s.id_solicitud, t.nombre AS tipo, s.fecha_inicio, s.fecha_fin, s.dias, s.dias_arrastre,
            s.estado, h.uid_actor, h.comentario
     FROM solicitudes s
     JOIN tipos_ausencia t USING (id_tipo)
     LEFT JOIN historial_solicitudes h
            ON h.id_historial = (SELECT MAX(h2.id_historial) FROM historial_solicitudes h2
                                 WHERE h2.id_solicitud = s.id_solicitud
                                   AND h2.estado_nuevo IN ('aprobada', 'denegada'))
     WHERE s.uid = ? AND s.anio >= YEAR(CURRENT_DATE) - 1
     ORDER BY s.fecha_inicio DESC"
);
$solicitudes->execute([$usuario['uid']]);

$festivos = $db->prepare('SELECT f.fecha, f.descripcion, ft.estado, ft.validado_por, ft.comentario
                          FROM festivos_trabajados ft JOIN festivos f USING (id_festivo)
                          WHERE ft.uid = ? AND YEAR(f.fecha) >= YEAR(CURRENT_DATE) - 1
                          ORDER BY f.fecha DESC');
$festivos->execute([$usuario['uid']]);

function fecha(string $f): string
{
    return (new DateTimeImmutable($f))->format('d/m/Y');
}

cabecera('Inicio');
?>
<p class="acciones">
    <a class="boton" href="/solicitud.php">Nueva solicitud</a>
    <a class="boton secundario" href="/festivo.php">Declarar festivo trabajado</a>
</p>

<h2>Saldo de vacaciones</h2>
<?php $filas = $saldos->fetchAll(); ?>
<?php if (!$filas): ?>
<p>No tienes saldo asignado para este año. Contacta con un gestor.</p>
<?php else: ?>
<table>
    <thead><tr><th>Año</th><th>Asignados</th><th>Arrastrados</th><th>Festivos compensados</th>
               <th>Solicitados</th><th>Disponibles</th></tr></thead>
    <tbody>
    <?php foreach ($filas as $s): ?>
    <tr>
        <td><?= e($s['anio']) ?></td>
        <td><?= e($s['asignados']) ?></td>
        <td><?= e($s['arrastrados']) ?>
            <?php if ($s['arrastre_vigente'] > 0): ?>
            <small>(<?= e($s['arrastre_vigente']) ?> hasta el <?= e(fecha($s['fecha_limite_arrastre'])) ?>)</small>
            <?php endif; ?></td>
        <td><?= e($s['compensados']) ?></td>
        <td><?= e($s['reservados']) ?></td>
        <td><strong><?= e($s['disponibles']) ?></strong></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<p class="nota">Las solicitudes pendientes ya descuentan del saldo; si se deniegan o se cancelan, los días se recuperan.</p>
<?php endif; ?>

<h2>Mis solicitudes</h2>
<?php $filas = $solicitudes->fetchAll(); ?>
<?php if (!$filas): ?>
<p>No tienes solicitudes.</p>
<?php else: ?>
<table>
    <thead><tr><th>Tipo</th><th>Desde</th><th>Hasta</th><th>Días</th><th>Estado</th><th>Observaciones</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($filas as $s): ?>
    <tr>
        <td><?= e($s['tipo']) ?></td>
        <td><?= e(fecha($s['fecha_inicio'])) ?></td>
        <td><?= e(fecha($s['fecha_fin'])) ?></td>
        <td><?= e($s['dias']) ?><?php if ($s['dias_arrastre'] > 0): ?>
            <small>(<?= e($s['dias_arrastre']) ?> de arrastre)</small><?php endif; ?></td>
        <td><span class="estado <?= e($s['estado']) ?>"><?= e($s['estado']) ?></span></td>
        <td><?php if ($s['uid_actor']): ?>Por <?= e($s['uid_actor']) ?><?php endif; ?>
            <?php if ($s['comentario']): ?>: <?= e($s['comentario']) ?><?php endif; ?></td>
        <td><?php if ($s['estado'] === 'pendiente'): ?>
            <form method="post" action="/cancelar.php" class="en-linea">
                <?= csrf_campo() ?>
                <input type="hidden" name="id" value="<?= e($s['id_solicitud']) ?>">
                <button type="submit" class="secundario">Cancelar</button>
            </form>
            <?php endif; ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>

<h2>Festivos trabajados</h2>
<?php $filas = $festivos->fetchAll(); ?>
<?php if (!$filas): ?>
<p>No has declarado festivos trabajados.</p>
<?php else: ?>
<table>
    <thead><tr><th>Fecha</th><th>Festivo</th><th>Estado</th><th>Observaciones</th></tr></thead>
    <tbody>
    <?php foreach ($filas as $f): ?>
    <tr>
        <td><?= e(fecha($f['fecha'])) ?></td>
        <td><?= e($f['descripcion']) ?></td>
        <td><span class="estado <?= e($f['estado']) ?>"><?= e($f['estado']) ?></span></td>
        <td><?php if ($f['validado_por']): ?>Por <?= e($f['validado_por']) ?><?php endif; ?>
            <?php if ($f['comentario']): ?>: <?= e($f['comentario']) ?><?php endif; ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
<?php
pie();

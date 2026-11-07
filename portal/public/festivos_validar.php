<?php
// Validación de festivos trabajados por un gestor.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/festivos.php';
require_once PAC_RAIZ . '/includes/gestion.php';
require_once PAC_RAIZ . '/includes/plantilla.php';

$gestor = exigir_gestor();
$db = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validar();
    try {
        $decision = (string) ($_POST['decision'] ?? '');
        validar_festivo((int) ($_POST['id'] ?? 0), $gestor['uid'], $decision, $_POST['comentario'] ?? null);
        flash('ok', $decision === 'validado' ? 'Festivo validado: suma un día al saldo del empleado.' : 'Festivo rechazado.');
    } catch (ReglaException $e) {
        flash('error', $e->getMessage());
    }
    redirigir('/festivos_validar.php');
}

$filas = $db->query(
    "SELECT ft.id_festivo_trabajado, ft.uid, CONCAT(e.nombre, ' ', e.apellidos) AS empleado,
            COALESCE(g.nombre, 'sin grupo') AS grupo, f.fecha, f.descripcion, ft.estado,
            ft.fecha_declaracion, ft.validado_por, ft.fecha_validacion, ft.comentario,
            " . FESTIVO_EN_PLAZO . " AS en_plazo
     FROM festivos_trabajados ft
     JOIN festivos f USING (id_festivo)
     JOIN empleados e USING (uid)
     LEFT JOIN grupos_turno g USING (id_grupo_turno)
     WHERE YEAR(f.fecha) >= YEAR(CURRENT_DATE) - 1
     ORDER BY ft.estado = 'pendiente' DESC, f.fecha DESC"
)->fetchAll();

cabecera('Festivos trabajados');
menu_gestion('/festivos_validar.php');
?>
<?php if (!$filas): ?>
<p>No hay festivos trabajados declarados.</p>
<?php else: ?>
<table>
    <thead><tr><th>Empleado</th><th>Grupo</th><th>Festivo</th><th>Declarado</th><th>Estado</th><th>Decisión</th></tr></thead>
    <tbody>
    <?php foreach ($filas as $f): ?>
    <tr>
        <td><?= e($f['empleado']) ?><br><small><?= e($f['uid']) ?></small></td>
        <td><?= e($f['grupo']) ?></td>
        <td><?= e(fecha_es($f['fecha'])) ?><br><small><?= e($f['descripcion']) ?></small></td>
        <td><?= e(fecha_es($f['fecha_declaracion'], true)) ?></td>
        <td><span class="estado <?= e($f['estado']) ?>"><?= e($f['estado']) ?></span></td>
        <td>
        <?php if ($f['estado'] === 'pendiente' && $f['uid'] === $gestor['uid']): ?>
            <small>Festivo propio: debe validarlo otro gestor.</small>
        <?php elseif ($f['estado'] === 'pendiente'): ?>
            <form method="post" action="/festivos_validar.php" class="decision">
                <?= csrf_campo() ?>
                <input type="hidden" name="id" value="<?= e($f['id_festivo_trabajado']) ?>">
                <input type="text" name="comentario" maxlength="255" placeholder="Comentario (obligatorio al rechazar)">
                <?php if ($f['en_plazo']): ?>
                <button type="submit" name="decision" value="validado">Validar</button>
                <?php endif; ?>
                <button type="submit" name="decision" value="rechazado" class="secundario">Rechazar</button>
            </form>
        <?php else: ?>
            <?= e($f['validado_por']) ?>, <?= e(fecha_es($f['fecha_validacion'], true)) ?>
            <?php if ($f['comentario']): ?><br><small><?= e($f['comentario']) ?></small><?php endif; ?>
        <?php endif; ?>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php endif; ?>
<?php
pie();

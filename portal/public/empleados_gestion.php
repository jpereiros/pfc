<?php
// Gestión de empleados: grupo de turno, acceso al portal y saldo anual.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/empleados.php';
require_once PAC_RAIZ . '/includes/gestion.php';
require_once PAC_RAIZ . '/includes/plantilla.php';

$gestor = exigir_gestor();
$db = db();

$anios = $db->query('SELECT anio FROM ejercicios WHERE anio <= YEAR(CURRENT_DATE) ORDER BY anio')->fetchAll(PDO::FETCH_COLUMN);
$grupos = $db->query('SELECT id_grupo_turno, nombre FROM grupos_turno WHERE activo = 1 ORDER BY nombre')
             ->fetchAll(PDO::FETCH_KEY_PAIR);
$f_anio = filtro('anio', array_map('strval', $anios), date('Y'));

function entero(string $campo): int
{
    $v = trim((string) ($_POST[$campo] ?? ''));
    if (!ctype_digit($v)) {
        throw new ReglaException('Los días deben ser números enteros.');
    }
    return (int) $v;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validar();
    try {
        $uid = (string) ($_POST['uid'] ?? '');
        $existe = $db->prepare('SELECT COUNT(*) FROM empleados WHERE uid = ?');
        $existe->execute([$uid]);
        if ((int) $existe->fetchColumn() === 0) {
            throw new ReglaException('Empleado no válido.');
        }
        $grupo = (string) ($_POST['grupo'] ?? '');
        if ($grupo !== '' && !isset($grupos[(int) $grupo])) {
            throw new ReglaException('Grupo de turno no válido.');
        }
        actualizar_empleado($uid, $gestor['uid'], $grupo === '' ? null : (int) $grupo,
                            isset($_POST['activo']), (int) $f_anio, entero('asignados'), entero('arrastrados'));
        flash('ok', "Datos de $uid actualizados.");
    } catch (ReglaException $e) {
        flash('error', $e->getMessage());
    }
    redirigir('/empleados_gestion.php?anio=' . urlencode($f_anio));
}

$c = $db->prepare("SELECT e.uid, CONCAT(e.nombre, ' ', e.apellidos) AS empleado, e.email, e.id_grupo_turno,
                          e.activo, e.fecha_alta, v.asignados, v.arrastrados, v.compensados, v.reservados, v.disponibles
                   FROM empleados e
                   LEFT JOIN v_saldo_vacaciones v ON v.uid = e.uid AND v.anio = ?
                   ORDER BY e.activo DESC, e.apellidos, e.nombre");
$c->execute([$f_anio]);
$filas = $c->fetchAll();

cabecera('Empleados');
menu_gestion('/empleados_gestion.php');
?>
<form method="get" action="/empleados_gestion.php" class="filtros">
    <label>Saldo del año
        <select name="anio">
            <?php foreach ($anios as $v): ?>
            <option value="<?= e($v) ?>" <?= (string) $v === $f_anio ? 'selected' : '' ?>><?= e($v) ?></option>
            <?php endforeach; ?>
        </select></label>
    <button type="submit">Ver</button>
</form>
<p class="nota">El nombre, los apellidos y el correo se toman de FreeIPA en cada acceso. Las altas a mitad de año
   reciben el saldo completo: ajústalo aquí si corresponde prorratearlo.</p>
<table>
    <thead><tr><th>Empleado</th><th>Alta</th><th>Grupo de turno</th><th>Acceso</th>
               <th>Asignados <?= e($f_anio) ?></th><th>Arrastrados</th><th>Solicitados</th><th>Disponibles</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($filas as $p): $form = 'f_' . md5($p['uid']); ?>
    <tr>
        <td><?= e($p['empleado']) ?><br><small><?= e($p['uid']) ?> · <?= e($p['email']) ?></small></td>
        <td><?= e(fecha_es($p['fecha_alta'])) ?></td>
        <td><select name="grupo" form="<?= $form ?>">
                <option value="">sin grupo</option>
                <?php foreach ($grupos as $id => $nombre): ?>
                <option value="<?= e($id) ?>" <?= (int) $p['id_grupo_turno'] === (int) $id ? 'selected' : '' ?>><?= e($nombre) ?></option>
                <?php endforeach; ?>
            </select></td>
        <td><input type="checkbox" name="activo" form="<?= $form ?>" <?= $p['activo'] ? 'checked' : '' ?>
                   aria-label="Acceso al portal"></td>
        <td><input type="number" name="asignados" form="<?= $form ?>" min="0" max="366" class="corto"
                   value="<?= e($p['asignados'] ?? config()['portal']['saldo_inicial']) ?>"></td>
        <td><input type="number" name="arrastrados" form="<?= $form ?>" min="0" max="366" class="corto"
                   value="<?= e($p['arrastrados'] ?? arrastre_previsto($p['uid'], (int) $f_anio)) ?>"></td>
        <td><?= e($p['reservados'] ?? '-') ?></td>
        <td><?= $p['disponibles'] === null ? '<small>sin saldo</small>' : '<strong>' . e($p['disponibles']) . '</strong>' ?></td>
        <td><form method="post" action="/empleados_gestion.php?anio=<?= e(urlencode($f_anio)) ?>" id="<?= $form ?>">
                <?= csrf_campo() ?>
                <input type="hidden" name="uid" value="<?= e($p['uid']) ?>">
                <button type="submit">Guardar</button>
            </form></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php
pie();

<?php
// Gestión de solicitudes: listado con filtros y decisión de las pendientes.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/gestion.php';
require_once PAC_RAIZ . '/includes/plantilla.php';

$gestor = exigir_gestor();
$db = db();

// Filtros: todos los valores se comprueban contra listas cerradas.
$anios = $db->query('SELECT anio FROM ejercicios ORDER BY anio')->fetchAll(PDO::FETCH_COLUMN);
$grupos = $db->query('SELECT id_grupo_turno, nombre FROM grupos_turno ORDER BY nombre')->fetchAll(PDO::FETCH_KEY_PAIR);
$empleados = $db->query('SELECT uid FROM empleados ORDER BY uid')->fetchAll(PDO::FETCH_COLUMN);

$f_estado = filtro('estado', ['pendiente', 'aprobada', 'denegada', 'cancelada', 'todas'], 'pendiente');
$f_anio = filtro('anio', array_map('strval', $anios), date('Y'));
$f_grupo = filtro('grupo', array_merge(['todos', 'sin'], array_map('strval', array_keys($grupos))), 'todos');
$f_uid = filtro('uid', array_merge(['todos'], $empleados), 'todos');

$where = ['s.anio = :anio'];
$param = ['anio' => $f_anio];
if ($f_estado !== 'todas') { $where[] = 's.estado = :estado'; $param['estado'] = $f_estado; }
if ($f_grupo === 'sin')     { $where[] = 'e.id_grupo_turno IS NULL'; }
elseif ($f_grupo !== 'todos') { $where[] = 'e.id_grupo_turno = :grupo'; $param['grupo'] = $f_grupo; }
if ($f_uid !== 'todos')     { $where[] = 's.uid = :uid'; $param['uid'] = $f_uid; }

$sql = "SELECT s.id_solicitud, s.uid, CONCAT(e.nombre, ' ', e.apellidos) AS empleado,
               COALESCE(g.nombre, 'sin grupo') AS grupo, g.calendario,
               t.nombre AS tipo, t.computo, s.fecha_inicio, s.fecha_fin, s.dias, s.dias_arrastre,
               s.motivo, s.estado, s.fecha_solicitud, h.uid_actor, h.comentario, h.fecha AS fecha_decision,
               v.disponibles
        FROM solicitudes s
        JOIN empleados e USING (uid)
        LEFT JOIN grupos_turno g USING (id_grupo_turno)
        JOIN tipos_ausencia t USING (id_tipo)
        LEFT JOIN historial_solicitudes h
               ON h.id_historial = (SELECT MAX(h2.id_historial) FROM historial_solicitudes h2
                                    WHERE h2.id_solicitud = s.id_solicitud
                                      AND h2.estado_nuevo IN ('aprobada', 'denegada'))
        LEFT JOIN v_saldo_vacaciones v ON v.uid = s.uid AND v.anio = s.anio
        WHERE " . implode(' AND ', $where) . "
        ORDER BY s.fecha_inicio, s.uid";
$c = $db->prepare($sql);
$c->execute($param);
$filas = $c->fetchAll();

cabecera('Gestión de solicitudes');
menu_gestion('/gestion.php');
?>
<form method="get" action="/gestion.php" class="filtros">
    <label>Estado
        <select name="estado">
            <?php foreach (['pendiente', 'aprobada', 'denegada', 'cancelada', 'todas'] as $v): ?>
            <option value="<?= e($v) ?>" <?= $v === $f_estado ? 'selected' : '' ?>><?= e($v) ?></option>
            <?php endforeach; ?>
        </select></label>
    <label>Año
        <select name="anio">
            <?php foreach ($anios as $v): ?>
            <option value="<?= e($v) ?>" <?= (string) $v === $f_anio ? 'selected' : '' ?>><?= e($v) ?></option>
            <?php endforeach; ?>
        </select></label>
    <label>Grupo
        <select name="grupo">
            <option value="todos">todos</option>
            <?php foreach ($grupos as $id => $nombre): ?>
            <option value="<?= e($id) ?>" <?= (string) $id === $f_grupo ? 'selected' : '' ?>><?= e($nombre) ?></option>
            <?php endforeach; ?>
            <option value="sin" <?= $f_grupo === 'sin' ? 'selected' : '' ?>>sin grupo</option>
        </select></label>
    <label>Empleado
        <select name="uid">
            <option value="todos">todos</option>
            <?php foreach ($empleados as $v): ?>
            <option value="<?= e($v) ?>" <?= $v === $f_uid ? 'selected' : '' ?>><?= e($v) ?></option>
            <?php endforeach; ?>
        </select></label>
    <button type="submit">Filtrar</button>
</form>

<?php if (!$filas): ?>
<p>No hay solicitudes con esos filtros.</p>
<?php else: ?>
<table>
    <thead><tr><th>Empleado</th><th>Grupo</th><th>Tipo</th><th>Desde</th><th>Hasta</th><th>Días</th>
               <th>Motivo</th><th>Estado</th><th>Decisión</th></tr></thead>
    <tbody>
    <?php foreach ($filas as $s): ?>
    <tr>
        <td><?= e($s['empleado']) ?><br><small><?= e($s['uid']) ?></small></td>
        <td><?= e($s['grupo']) ?></td>
        <td><?= e($s['tipo']) ?></td>
        <td><?= e(fecha_es($s['fecha_inicio'])) ?></td>
        <td><?= e(fecha_es($s['fecha_fin'])) ?></td>
        <td><?= e($s['dias']) ?>
            <?php if ($s['estado'] === 'pendiente' && $s['calendario'] === 'cuadrante' && $s['computo'] === 'laborables'): ?>
            <br><small>días de turno indicados: comprobar con el cuadrante</small><?php endif; ?>
            <?php if ($s['dias_arrastre'] > 0): ?><br><small><?= e($s['dias_arrastre']) ?> de arrastre</small><?php endif; ?></td>
        <td><?= e($s['motivo']) ?></td>
        <td><span class="estado <?= e($s['estado']) ?>"><?= e($s['estado']) ?></span></td>
        <td>
        <?php if ($s['estado'] === 'pendiente'): ?>
            <?php if ($s['uid'] === $gestor['uid']): ?><small>Solicitud propia: quedará marcada como autoaprobada.</small><?php endif; ?>
            <form method="post" action="/decidir.php" class="decision">
                <?= csrf_campo() ?>
                <input type="hidden" name="id" value="<?= e($s['id_solicitud']) ?>">
                <input type="hidden" name="volver" value="<?= e($_SERVER['QUERY_STRING'] ?? '') ?>">
                <input type="text" name="comentario" maxlength="255" placeholder="Comentario (obligatorio al denegar)">
                <button type="submit" name="decision" value="aprobada">Aprobar</button>
                <button type="submit" name="decision" value="denegada" class="secundario">Denegar</button>
            </form>
        <?php elseif ($s['uid_actor']): ?>
            <?= e($s['uid_actor']) ?>, <?= e(fecha_es($s['fecha_decision'], true)) ?>
            <?php if ($s['uid_actor'] === $s['uid']): ?><br><small class="autoaprobada">autoaprobada</small><?php endif; ?>
            <?php if ($s['comentario']): ?><br><small><?= e($s['comentario']) ?></small><?php endif; ?>
        <?php endif; ?>
        </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<p class="nota"><?= count($filas) ?> <?= count($filas) === 1 ? 'solicitud' : 'solicitudes' ?>.</p>
<?php endif; ?>
<?php
pie();

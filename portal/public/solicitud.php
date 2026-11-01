<?php
// Nueva solicitud de ausencia.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/solicitudes.php';
require_once PAC_RAIZ . '/includes/plantilla.php';

$usuario = exigir_sesion();
$db = db();

$tipos = $db->query('SELECT codigo, nombre, computo FROM tipos_ausencia WHERE activo = 1 ORDER BY id_tipo')->fetchAll();
$grupo = $db->prepare('SELECT g.nombre, g.calendario FROM empleados e
                       LEFT JOIN grupos_turno g USING (id_grupo_turno) WHERE e.uid = ?');
$grupo->execute([$usuario['uid']]);
$grupo = $grupo->fetch();
$cuadrante = ($grupo['calendario'] ?? null) === 'cuadrante';

// Valores del formulario (se conservan si hay un error).
$f = ['tipo' => 'vacaciones', 'inicio' => '', 'fin' => '', 'motivo' => '', 'dias_turno' => '', 'antes_limite' => ''];
$error = '';

// Campo numérico opcional: vacío -> null; si no es un entero, se rechaza.
function entero_opcional(string $v): ?int
{
    if ($v === '') {
        return null;
    }
    if (!ctype_digit($v)) {
        throw new ReglaException('Los días deben ser un número entero.');
    }
    return (int) $v;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validar();
    foreach ($f as $k => $_) {
        $f[$k] = trim((string) ($_POST[$k] ?? ''));
    }
    try {
        $id = crear_solicitud(
            $usuario['uid'], $f['tipo'], $f['inicio'], $f['fin'], $f['motivo'],
            $cuadrante ? entero_opcional($f['dias_turno']) : null,
            $cuadrante ? entero_opcional($f['antes_limite']) : null
        );
        $dias = $db->query('SELECT dias FROM solicitudes WHERE id_solicitud = ' . (int) $id)->fetchColumn();
        flash('ok', 'Solicitud registrada (' . $dias . ($dias == 1 ? ' día' : ' días') . '). Queda pendiente de aprobación.');
        redirigir('/inicio.php');
    } catch (ReglaException $e) {
        $error = $e->getMessage();
    }
}

cabecera('Nueva solicitud');
?>
<?php if ($error): ?>
<p class="error"><?= e($error) ?></p>
<?php endif; ?>
<form method="post" action="/solicitud.php" class="formulario ancho">
    <?= csrf_campo() ?>
    <label for="tipo">Tipo de ausencia</label>
    <select id="tipo" name="tipo">
        <?php foreach ($tipos as $t): ?>
        <option value="<?= e($t['codigo']) ?>" <?= $t['codigo'] === $f['tipo'] ? 'selected' : '' ?>>
            <?= e($t['nombre']) ?> (días <?= e($t['computo']) ?>)</option>
        <?php endforeach; ?>
    </select>

    <label for="inicio">Desde</label>
    <input type="date" id="inicio" name="inicio" value="<?= e($f['inicio']) ?>" required>
    <label for="fin">Hasta (incluido)</label>
    <input type="date" id="fin" name="fin" value="<?= e($f['fin']) ?>" required>

    <?php if ($cuadrante): ?>
    <fieldset>
        <legend>Turnos (grupo <?= e($grupo['nombre']) ?>)</legend>
        <p class="nota">Tus días laborables dependen del cuadrante. Indica cuántos días de turno
            tienes en ese periodo. No se aplica a la baja médica ni a los permisos, que se cuentan en días naturales.</p>
        <label for="dias_turno">Días de turno afectados</label>
        <input type="number" id="dias_turno" name="dias_turno" min="1" value="<?= e($f['dias_turno']) ?>">
        <label for="antes_limite">De ellos, días antes de la fecha límite del arrastre</label>
        <input type="number" id="antes_limite" name="antes_limite" min="0" value="<?= e($f['antes_limite']) ?>">
        <p class="nota">Solo si son vacaciones y el periodo cruza la fecha límite del arrastre (el portal lo indicará).</p>
    </fieldset>
    <?php endif; ?>

    <label for="motivo">Motivo (opcional)</label>
    <input type="text" id="motivo" name="motivo" maxlength="255" value="<?= e($f['motivo']) ?>">
    <p class="nota">No indiques diagnósticos ni datos médicos: para una baja médica bastan las fechas.</p>

    <p class="acciones">
        <button type="submit">Enviar solicitud</button>
        <a class="boton secundario" href="/inicio.php">Volver</a>
    </p>
</form>
<?php
pie();

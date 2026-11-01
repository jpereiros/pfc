<?php
// Declaración de un festivo trabajado.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/calendario.php';
require_once PAC_RAIZ . '/includes/festivos.php';
require_once PAC_RAIZ . '/includes/plantilla.php';

$usuario = exigir_sesion();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validar();
    try {
        declarar_festivo($usuario['uid'], (int) ($_POST['id_festivo'] ?? 0));
        flash('ok', 'Festivo trabajado declarado. Queda pendiente de validación por un gestor.');
        redirigir('/inicio.php');
    } catch (ReglaException $e) {
        $error = $e->getMessage();
    }
}

$festivos = festivos_declarables($usuario['uid']);

cabecera('Declarar festivo trabajado');
?>
<?php if ($error): ?>
<p class="error"><?= e($error) ?></p>
<?php endif; ?>
<p>Cada festivo trabajado, una vez validado por un gestor, suma un día a tu saldo de vacaciones del año del festivo.</p>
<?php if (!$festivos): ?>
<p>No hay festivos pendientes de declarar.</p>
<?php else: ?>
<form method="post" action="/festivo.php" class="formulario">
    <?= csrf_campo() ?>
    <label for="id_festivo">Festivo</label>
    <select id="id_festivo" name="id_festivo">
        <?php foreach ($festivos as $f): ?>
        <option value="<?= e($f['id_festivo']) ?>">
            <?= e((new DateTimeImmutable($f['fecha']))->format('d/m/Y')) ?> · <?= e($f['descripcion']) ?></option>
        <?php endforeach; ?>
    </select>
    <button type="submit">Declarar</button>
</form>
<?php endif; ?>
<p><a href="/inicio.php">Volver</a></p>
<?php
pie();

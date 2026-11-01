<?php
// Informes para gestores: mensual de ausencias aprobadas y anual por empleado.
// Se muestran en HTML (transformación XSLT en el servidor) o se descargan en XML.
// En ambos casos, el XML se valida antes contra el esquema.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/gestion.php';
require_once PAC_RAIZ . '/includes/informes.php';
require_once PAC_RAIZ . '/includes/plantilla.php';

$gestor = exigir_gestor();
$db = db();

$anios = array_map('strval', $db->query('SELECT anio FROM ejercicios ORDER BY anio')->fetchAll(PDO::FETCH_COLUMN));
$empleados = $db->query('SELECT uid FROM empleados ORDER BY uid')->fetchAll(PDO::FETCH_COLUMN);

$tipo = filtro('tipo', ['mensual', 'empleado'], 'mensual');
$anio = (int) filtro('anio', $anios, date('Y'));
$mes = (int) filtro('mes', array_map('strval', range(1, 12)), date('n'));
$uid = filtro('uid', $empleados, $empleados[0] ?? '');
$formato = filtro('formato', ['html', 'xml'], 'html');
$generar = isset($_GET['tipo']);

$html = '';
$error = '';
if ($generar) {
    try {
        $xml = $tipo === 'mensual' ? informe_mensual($anio, $mes, $gestor['uid'])
                                   : informe_empleado($uid, $anio, $gestor['uid']);
        $errores = validar_informe($xml);
        if ($errores) {
            // No debería ocurrir: indicaría un dato inesperado o un error del portal.
            error_log('PAC informe no válido: ' . implode(' | ', $errores));
            throw new ReglaException('El informe generado no es válido y no se muestra. El error ha quedado registrado.');
        }
        error_log("PAC informe: gestor={$gestor['uid']} tipo=$tipo anio=$anio "
            . ($tipo === 'mensual' ? "mes=$mes" : "uid=$uid") . " formato=$formato");

        if ($formato === 'xml') {
            $nombre = $tipo === 'mensual' ? sprintf('ausencias_%04d-%02d.xml', $anio, $mes) : "informe_{$uid}_$anio.xml";
            header('Content-Type: application/xml; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . $nombre . '"');
            header('Cache-Control: no-store');
            echo $xml->saveXML();
            exit;
        }
        $html = transformar_informe($xml);
    } catch (ReglaException $e) {
        $error = $e->getMessage();
    }
}

$meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto',
          'septiembre', 'octubre', 'noviembre', 'diciembre'];

cabecera('Informes');
menu_gestion('/informe.php');
?>
<form method="get" action="/informe.php" class="filtros">
    <label>Informe
        <select name="tipo">
            <option value="mensual" <?= $tipo === 'mensual' ? 'selected' : '' ?>>Mensual: ausencias aprobadas</option>
            <option value="empleado" <?= $tipo === 'empleado' ? 'selected' : '' ?>>Anual por empleado</option>
        </select></label>
    <label>Año
        <select name="anio">
            <?php foreach ($anios as $v): ?>
            <option value="<?= e($v) ?>" <?= (int) $v === $anio ? 'selected' : '' ?>><?= e($v) ?></option>
            <?php endforeach; ?>
        </select></label>
    <label>Mes (informe mensual)
        <select name="mes">
            <?php foreach ($meses as $i => $m): ?>
            <option value="<?= $i + 1 ?>" <?= $i + 1 === $mes ? 'selected' : '' ?>><?= e($m) ?></option>
            <?php endforeach; ?>
        </select></label>
    <label>Empleado (informe anual)
        <select name="uid">
            <?php foreach ($empleados as $v): ?>
            <option value="<?= e($v) ?>" <?= $v === $uid ? 'selected' : '' ?>><?= e($v) ?></option>
            <?php endforeach; ?>
        </select></label>
    <button type="submit" name="formato" value="html">Ver</button>
    <button type="submit" name="formato" value="xml" class="secundario">Descargar XML</button>
</form>
<?php if ($error): ?>
<p class="error"><?= e($error) ?></p>
<?php endif; ?>
<?= $html /* generado por XSLT a partir de un XML construido con DOM: el texto ya va escapado */ ?>
<?php
pie();

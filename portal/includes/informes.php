<?php
// Informes en XML: se generan con DOM a partir de la base de datos, se validan
// contra xml/informe.xsd y se transforman a HTML con xml/informe.xsl.
// Los informes no incluyen el motivo de las solicitudes: no hace falta para
// el resumen y podría contener datos personales (minimización de datos, RGPD).

function xml_hijo(DOMDocument $d, DOMElement $padre, string $nombre, ?string $texto = null, array $attr = []): DOMElement
{
    $e = $d->createElement($nombre);
    if ($texto !== null) {
        $e->appendChild($d->createTextNode($texto));   // DOM escapa &, < y > por sí solo
    }
    foreach ($attr as $k => $v) {
        $e->setAttribute($k, (string) $v);
    }
    return $padre->appendChild($e);
}

function xml_fecha_hora(string $f): string
{
    return (new DateTimeImmutable($f))->format(DATE_ATOM);   // 2026-11-01T14:01:33+01:00
}

function xml_raiz(DOMDocument $d, string $nombre, int $anio, string $gestor): DOMElement
{
    $raiz = $d->appendChild($d->createElement($nombre));
    $raiz->setAttribute('anio', (string) $anio);
    $raiz->setAttribute('generado', (new DateTimeImmutable())->format(DATE_ATOM));
    $raiz->setAttribute('generado_por', $gestor);
    return $raiz;
}

// Ausencias aprobadas que tocan el mes indicado, agrupadas por grupo de turno.
function informe_mensual(int $anio, int $mes, string $gestor): DOMDocument
{
    $desde = sprintf('%04d-%02d-01', $anio, $mes);
    $hasta = (new DateTimeImmutable($desde))->modify('last day of this month')->format('Y-m-d');

    $c = db()->prepare(
        "SELECT s.id_solicitud, s.uid, CONCAT(e.nombre, ' ', e.apellidos) AS empleado,
                COALESCE(g.nombre, 'sin grupo') AS grupo, t.codigo, t.nombre AS tipo,
                s.fecha_inicio, s.fecha_fin, s.dias
         FROM solicitudes s
         JOIN empleados e USING (uid)
         LEFT JOIN grupos_turno g USING (id_grupo_turno)
         JOIN tipos_ausencia t USING (id_tipo)
         WHERE s.estado = 'aprobada' AND s.fecha_inicio <= ? AND s.fecha_fin >= ?
         ORDER BY grupo, s.fecha_inicio, s.uid"
    );
    $c->execute([$hasta, $desde]);

    $d = new DOMDocument('1.0', 'UTF-8');
    $d->formatOutput = true;
    $raiz = xml_raiz($d, 'informe_mensual', $anio, $gestor);
    $raiz->setAttribute('mes', (string) $mes);

    $nodos = [];
    foreach ($c as $s) {
        if (!isset($nodos[$s['grupo']])) {
            $nodos[$s['grupo']] = xml_hijo($d, $raiz, 'grupo', null, ['nombre' => $s['grupo']]);
        }
        $a = xml_hijo($d, $nodos[$s['grupo']], 'ausencia', null, ['id' => $s['id_solicitud'], 'uid' => $s['uid']]);
        xml_hijo($d, $a, 'empleado', $s['empleado']);
        xml_hijo($d, $a, 'tipo', $s['tipo'], ['codigo' => $s['codigo']]);
        xml_hijo($d, $a, 'inicio', $s['fecha_inicio']);
        xml_hijo($d, $a, 'fin', $s['fecha_fin']);
        xml_hijo($d, $a, 'dias', (string) $s['dias']);
    }
    foreach ($nodos as $g) {
        $g->setAttribute('ausencias', (string) $g->getElementsByTagName('ausencia')->length);
    }
    return $d;
}

// Año completo de un empleado: saldo, solicitudes con su última decisión y festivos trabajados.
function informe_empleado(string $uid, int $anio, string $gestor): DOMDocument
{
    $db = db();
    $emp = $db->prepare("SELECT e.uid, CONCAT(e.nombre, ' ', e.apellidos) AS nombre, e.email,
                                COALESCE(g.nombre, 'sin grupo') AS grupo
                         FROM empleados e LEFT JOIN grupos_turno g USING (id_grupo_turno) WHERE e.uid = ?");
    $emp->execute([$uid]);
    $emp = $emp->fetch() ?: throw new ReglaException('Empleado no válido.');

    $d = new DOMDocument('1.0', 'UTF-8');
    $d->formatOutput = true;
    $raiz = xml_raiz($d, 'informe_empleado', $anio, $gestor);

    $e = xml_hijo($d, $raiz, 'empleado', null, ['uid' => $emp['uid']]);
    xml_hijo($d, $e, 'nombre', $emp['nombre']);
    xml_hijo($d, $e, 'email', $emp['email']);
    xml_hijo($d, $e, 'grupo', $emp['grupo']);

    $s = $db->prepare('SELECT asignados, arrastrados, compensados, reservados, disponibles
                       FROM v_saldo_vacaciones WHERE uid = ? AND anio = ?');
    $s->execute([$uid, $anio]);
    if ($s = $s->fetch()) {
        xml_hijo($d, $raiz, 'saldo', null, [
            'asignados' => $s['asignados'], 'arrastrados' => $s['arrastrados'],
            'compensados' => $s['compensados'], 'solicitados' => $s['reservados'],
            'disponibles' => $s['disponibles'],
        ]);
    }

    $sol = $db->prepare(
        "SELECT s.id_solicitud, t.codigo, t.nombre AS tipo, s.fecha_inicio, s.fecha_fin, s.dias,
                s.dias_arrastre, s.estado, h.uid_actor, h.fecha, h.comentario
         FROM solicitudes s
         JOIN tipos_ausencia t USING (id_tipo)
         LEFT JOIN historial_solicitudes h
                ON h.id_historial = (SELECT MAX(h2.id_historial) FROM historial_solicitudes h2
                                     WHERE h2.id_solicitud = s.id_solicitud
                                       AND h2.estado_nuevo IN ('aprobada', 'denegada'))
         WHERE s.uid = ? AND s.anio = ?
         ORDER BY s.fecha_inicio"
    );
    $sol->execute([$uid, $anio]);
    $lista = xml_hijo($d, $raiz, 'solicitudes');
    foreach ($sol as $r) {
        $auto = $r['estado'] === 'aprobada' && $r['uid_actor'] === $uid;
        $n = xml_hijo($d, $lista, 'solicitud', null, [
            'id' => $r['id_solicitud'], 'estado' => $r['estado'], 'autoaprobada' => $auto ? 'true' : 'false',
        ]);
        xml_hijo($d, $n, 'tipo', $r['tipo'], ['codigo' => $r['codigo']]);
        xml_hijo($d, $n, 'inicio', $r['fecha_inicio']);
        xml_hijo($d, $n, 'fin', $r['fecha_fin']);
        xml_hijo($d, $n, 'dias', (string) $r['dias']);
        xml_hijo($d, $n, 'dias_arrastre', (string) $r['dias_arrastre']);
        if ($r['uid_actor']) {
            xml_hijo($d, $n, 'decision', (string) $r['comentario'],
                     ['gestor' => $r['uid_actor'], 'fecha' => xml_fecha_hora($r['fecha'])]);
        }
    }

    $fest = $db->prepare('SELECT f.fecha, f.descripcion, ft.estado, ft.validado_por
                          FROM festivos_trabajados ft JOIN festivos f USING (id_festivo)
                          WHERE ft.uid = ? AND YEAR(f.fecha) = ? ORDER BY f.fecha');
    $fest->execute([$uid, $anio]);
    $lista = xml_hijo($d, $raiz, 'festivos_trabajados');
    foreach ($fest as $f) {
        $attr = ['fecha' => $f['fecha'], 'estado' => $f['estado']];
        if ($f['validado_por']) {
            $attr['validado_por'] = $f['validado_por'];
        }
        xml_hijo($d, $lista, 'festivo', $f['descripcion'], $attr);
    }
    return $d;
}

// Valida contra el XSD. Devuelve la lista de errores (vacía si es válido).
function validar_informe(DOMDocument $d): array
{
    $previo = libxml_use_internal_errors(true);
    libxml_clear_errors();
    // Se valida el texto serializado y no el árbol en memoria: así los errores
    // indican la línea del XML que se descargaría.
    $copia = new DOMDocument();
    $copia->loadXML($d->saveXML());
    $ok = $copia->schemaValidate(PAC_RAIZ . '/xml/informe.xsd');
    $errores = array_map(fn($e) => trim($e->message) . " (línea {$e->line})", libxml_get_errors());
    libxml_clear_errors();
    libxml_use_internal_errors($previo);
    return $ok ? [] : $errores;
}

function transformar_informe(DOMDocument $d): string
{
    $xsl = new DOMDocument();
    $xsl->load(PAC_RAIZ . '/xml/informe.xsl');
    $p = new XSLTProcessor();
    $p->importStylesheet($xsl);
    return (string) $p->transformToXml($d);
}

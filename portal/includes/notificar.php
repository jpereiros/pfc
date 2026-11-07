<?php
// Avisos por correo con PHPMailer, a través del Postfix de VM2.
// Dentro de una transacción el aviso solo se apunta: en_transaccion() lo envía
// al confirmarla y lo descarta si se deshace. Así no sale un correo por algo que
// no llegó a guardarse, y el SMTP no alarga los bloqueos de la base de datos.
// Fuera de una transacción se envía en el momento.
use PHPMailer\PHPMailer\PHPMailer;

// Ejecuta $f en una transacción. Si ya hay una abierta (pruebas), se integra en ella.
// Los avisos por correo que genere $f se envían al confirmar y se descartan si se deshace.
function en_transaccion(callable $f): mixed
{
    $db = db();
    if ($db->inTransaction()) {
        return $f($db);
    }
    $db->beginTransaction();
    try {
        $r = $f($db);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        avisos_descartar();
        throw $e;
    }
    avisos_enviar();
    return $r;
}

function notificar(string $evento, string $para, array $datos = []): void
{
    $pendientes = &avisos_pendientes();
    $pendientes[] = [$evento, $para, $datos];
    if (!db()->inTransaction()) {
        avisos_enviar();
    }
}

function &avisos_pendientes(): array
{
    static $pendientes = [];
    return $pendientes;
}

function avisos_descartar(): void
{
    $pendientes = &avisos_pendientes();
    $pendientes = [];
}

// Un fallo al enviar no deshace la operación, que ya está guardada: se registra
// en el log y se avisa a quien la hizo para que informe por otra vía.
function avisos_enviar(): void
{
    $pendientes = &avisos_pendientes();
    $lista = $pendientes;
    $pendientes = [];
    foreach ($lista as [$evento, $para, $datos]) {
        try {
            enviar_aviso($evento, $para, $datos);
        } catch (Throwable $e) {
            error_log("PAC aviso: evento=$evento para=$para ERROR " . $e->getMessage());
            flash('aviso', 'La operación se ha guardado, pero no se ha podido enviar el aviso por correo.');
        }
    }
}

function enviar_aviso(string $evento, string $para, array $datos): void
{
    // Los gestores reciben los avisos de solicitudes y festivos, salvo los suyos propios.
    $db = db();
    if ($para === 'gestores') {
        $c = $db->prepare("SELECT email FROM empleados WHERE rol = 'gestion' AND activo = 1 AND uid <> ?");
        $c->execute([$datos['uid']]);
    } else {
        $c = $db->prepare('SELECT email FROM empleados WHERE uid = ?');
        $c->execute([$para]);
    }
    $destinos = $c->fetchAll(PDO::FETCH_COLUMN);
    if (!$destinos) {
        error_log("PAC aviso: evento=$evento para=$para sin destinatarios");
        return;
    }

    [$asunto, $cuerpo] = texto_aviso($evento, $datos);

    $cfg = config()['correo'];
    require_once $cfg['phpmailer'] . '/Exception.php';
    require_once $cfg['phpmailer'] . '/PHPMailer.php';
    require_once $cfg['phpmailer'] . '/SMTP.php';

    $m = new PHPMailer(true);   // lanza excepción si falla
    $m->isSMTP();
    $m->Host = $cfg['smtp_host'];
    $m->Port = $cfg['smtp_puerto'];
    $m->SMTPAuth = false;
    // Postfix anuncia STARTTLS con un certificado autofirmado. La conexión no sale de VM2.
    $m->SMTPAutoTLS = false;
    $m->Timeout = 10;
    $m->CharSet = PHPMailer::CHARSET_UTF8;
    $m->setFrom($cfg['remitente'], $cfg['nombre_remitente']);
    foreach ($destinos as $d) {
        $m->addAddress($d);
    }
    $m->Subject = $asunto;
    $m->Body = $cuerpo . "\n\n-- \n" . $cfg['nombre_remitente'] . "\n" . $cfg['url_portal'] . "\n";
    $m->send();

    error_log("PAC aviso: evento=$evento a=" . implode(',', $destinos) . ' enviado');
}

// Asunto y cuerpo de cada aviso, en texto plano. Los datos se leen de la base de
// datos ya confirmada. El motivo de la solicitud no se incluye (minimización de datos).
function texto_aviso(string $evento, array $datos): array
{
    $db = db();
    $url = config()['correo']['url_portal'];
    $fecha = fn(string $f): string => (new DateTimeImmutable($f))->format('d/m/Y');
    $nombre = function (string $uid) use ($db): string {
        $c = $db->prepare("SELECT CONCAT(nombre, ' ', apellidos) FROM empleados WHERE uid = ?");
        $c->execute([$uid]);
        return (string) $c->fetchColumn();
    };
    $comentario = trim((string) ($datos['comentario'] ?? ''));
    $comentario = $comentario === '' ? '' : "\nComentario del gestor: $comentario\n";

    if (str_starts_with($evento, 'solicitud_')) {
        $c = $db->prepare('SELECT s.uid, s.fecha_inicio, s.fecha_fin, s.dias, t.nombre AS tipo
                           FROM solicitudes s JOIN tipos_ausencia t USING (id_tipo)
                           WHERE s.id_solicitud = ?');
        $c->execute([$datos['id']]);
        $s = $c->fetch();
        $tipo = mb_strtolower($s['tipo']);
        $periodo = $s['fecha_inicio'] === $s['fecha_fin']
            ? 'del ' . $fecha($s['fecha_inicio'])
            : 'del ' . $fecha($s['fecha_inicio']) . ' al ' . $fecha($s['fecha_fin']);
        $dias = $s['dias'] . ($s['dias'] == 1 ? ' día' : ' días');

        if ($evento === 'solicitud_creada') {
            $empleado = $nombre($s['uid']);
            return ["Nueva solicitud: $empleado, $tipo $periodo",
                    "$empleado ha registrado una solicitud de $tipo $periodo ($dias).\n\n"
                    . "Está pendiente de decisión en el área de gestión del portal:\n$url/gestion.php"];
        }
        $decision = $evento === 'solicitud_aprobada' ? 'aprobada' : 'denegada';
        return [ucfirst("solicitud $decision: $tipo $periodo"),
                "Tu solicitud de $tipo $periodo ($dias) ha sido $decision por " . $nombre($datos['gestor']) . ".\n"
                . $comentario
                . "\nPuedes consultarla en el portal:\n$url/inicio.php"];
    }

    $c = $db->prepare('SELECT descripcion FROM festivos WHERE fecha = ?');
    $c->execute([$datos['fecha']]);
    $festivo = $fecha($datos['fecha']) . ' (' . $c->fetchColumn() . ')';

    if ($evento === 'festivo_declarado') {
        $empleado = $nombre($datos['uid']);
        return ["Festivo trabajado: $empleado, $festivo",
                "$empleado ha declarado que trabajó el festivo $festivo.\n\n"
                . "Está pendiente de validación en el área de gestión del portal:\n$url/festivos_validar.php"];
    }
    if ($evento === 'festivo_validado') {
        // Un festivo del año anterior ya no suma a ese año, que está cerrado, sino a su arrastre.
        $c = $db->prepare('SELECT YEAR(?) < YEAR(CURRENT_DATE), fecha_limite_arrastre
                           FROM ejercicios WHERE anio = YEAR(?) + 1');
        $c->execute([$datos['fecha'], $datos['fecha']]);
        [$cerrado, $limite] = $c->fetch(PDO::FETCH_NUM) ?: [0, null];
        $suma = $cerrado
            ? 'Suma un día al arrastre de ' . substr($limite, 0, 4) . ', que puedes usar hasta el ' . $fecha($limite)
            : 'Suma un día a tu saldo de vacaciones de ' . substr($datos['fecha'], 0, 4);
        return ["Festivo trabajado validado: $festivo",
                "Tu declaración del festivo $festivo ha sido validada por " . $nombre($datos['gestor']) . ".\n"
                . "$suma.\n"
                . "\nPuedes consultarlo en el portal:\n$url/inicio.php"];
    }
    return ["Festivo trabajado rechazado: $festivo",
            "Tu declaración del festivo $festivo ha sido rechazada por " . $nombre($datos['gestor']) . ".\n"
            . $comentario
            . "\nPuedes consultarlo en el portal:\n$url/inicio.php"];
}

<?php
// Pruebas de las reglas de solicitudes (apartado 4.3).
// Se ejecuta dentro del contenedor web, fuera de la parte publicada:
//   podman exec pac-web php /var/www/html/pruebas/reglas.php
// Todo ocurre en una transacción que se deshace al final: no modifica datos.
// Al empezar se prepara un escenario conocido, para que el resultado no dependa
// de lo que haya en la base de datos.
// Las pruebas se ejecutan siempre con fecha 1/11/2026, en PHP y en MariaDB, para
// que el resultado no dependa del día en que se lancen.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/empleados.php';
require_once PAC_RAIZ . '/includes/solicitudes.php';
require_once PAC_RAIZ . '/includes/festivos.php';
require_once PAC_RAIZ . '/includes/auth.php';

define('PAC_HOY', '2026-11-01');
$db = db();
$db->exec("SET timestamp = UNIX_TIMESTAMP('" . PAC_HOY . "')");   // CURRENT_DATE de esta conexión
$db->beginTransaction();
$n = 0;
$fallos = 0;

function caso(string $desc, callable $f, string $esperado): void
{
    global $n, $fallos;
    $n++;
    try {
        $r = $f();
        $obtenido = 'OK ' . $r;
    } catch (ReglaException $e) {
        $obtenido = 'RECHAZO: ' . $e->getMessage();
    }
    $bien = str_starts_with($obtenido, $esperado);
    if (!$bien) {
        $fallos++;
    }
    printf("%2d %-4s %s\n   -> %s\n", $n, $bien ? 'bien' : 'MAL', $desc, $obtenido);
}

function dias_de(int $id): string
{
    $s = db()->query("SELECT dias, dias_arrastre FROM solicitudes WHERE id_solicitud = $id")->fetch();
    return "(id $id: {$s['dias']} días, {$s['dias_arrastre']} de arrastre)";
}

function disponibles(string $uid, int $anio): int
{
    $c = db()->prepare('SELECT disponibles FROM v_saldo_vacaciones WHERE uid = ? AND anio = ?');
    $c->execute([$uid, $anio]);
    return (int) $c->fetchColumn();
}

// Escenario de las pruebas: sin DELETE (pac_app no lo tiene), todo se deshace al final.
$pruebas = "('ana.lopez', 'carlos.ruiz', 'marta.diaz', 'jose.pereiro')";
$db->exec("UPDATE empleados
           SET activo = 1,
               id_grupo_turno = (SELECT g.id_grupo_turno FROM grupos_turno g
                                 WHERE g.nombre = CASE uid WHEN 'marta.diaz' THEN '24x5'
                                                           WHEN 'jose.pereiro' THEN '8x5'
                                                           ELSE '24x7' END)
           WHERE uid IN $pruebas");
$db->exec("UPDATE ejercicios SET fecha_limite_arrastre = CONCAT(anio, '-03-31') WHERE anio IN (2026, 2027)");
$db->exec("UPDATE saldos SET dias_asignados = 24, dias_arrastrados = 0 WHERE anio = 2026 AND uid IN $pruebas");
$db->exec("UPDATE solicitudes SET estado = 'cancelada' WHERE estado IN ('pendiente', 'aprobada') AND uid IN $pruebas");
$db->exec("UPDATE festivos_trabajados SET estado = 'pendiente' WHERE uid IN $pruebas");
$db->exec("UPDATE festivos SET fecha = fecha + INTERVAL 100 YEAR WHERE YEAR(fecha) = 2027");
$v_carlos = crear_solicitud('carlos.ruiz', 'vacaciones', '2026-11-16', '2026-11-20', null, 5);

echo "== Cómputo de días\n";
caso('José (8x5), vacaciones 21-31/12/2026: 9 días de lunes a viernes, 3 festivos (24, 25 y 31)',
     fn() => dias_de($GLOBALS['v_jose'] = crear_solicitud('jose.pereiro', 'vacaciones', '2026-12-21', '2026-12-31', null)), 'OK');
caso('José, vacaciones solo fin de semana 28-29/11/2026',
     fn() => crear_solicitud('jose.pereiro', 'vacaciones', '2026-11-28', '2026-11-29', null), 'RECHAZO: El periodo');
caso('Marta (24x5), asuntos propios el 8/12/2026 (festivo)',
     fn() => crear_solicitud('marta.diaz', 'asuntos_propios', '2026-12-08', '2026-12-08', null), 'RECHAZO: El periodo');
caso('Ana (24x7), vacaciones 16-22/11/2026 sin indicar días de turno',
     fn() => crear_solicitud('ana.lopez', 'vacaciones', '2026-11-16', '2026-11-22', null), 'RECHAZO: Indica cuántos');
caso('Ana (24x7), mismo periodo con 8 días de turno en 7 días naturales',
     fn() => crear_solicitud('ana.lopez', 'vacaciones', '2026-11-16', '2026-11-22', null, 8), 'RECHAZO: Indica cuántos');
caso('Ana (24x7), mismo periodo con 5 días de turno',
     fn() => dias_de($GLOBALS['v_ana'] = crear_solicitud('ana.lopez', 'vacaciones', '2026-11-16', '2026-11-22', null, 5)), 'OK');
caso('Ana, baja médica 3-9/12/2026: 7 días naturales',
     fn() => dias_de(crear_solicitud('ana.lopez', 'baja_medica', '2026-12-03', '2026-12-09', null)), 'OK');

echo "\n== Fechas\n";
caso('José, vacaciones con fecha pasada (15/10/2026)',
     fn() => crear_solicitud('jose.pereiro', 'vacaciones', '2026-10-15', '2026-10-16', null), 'RECHAZO: Solo las bajas');
caso('José, baja médica con fecha pasada (26-30/10/2026)',
     fn() => dias_de(crear_solicitud('jose.pereiro', 'baja_medica', '2026-10-26', '2026-10-30', null)), 'OK');
caso('José, solicitud que cruza de año (28/12/2026 - 4/1/2027)',
     fn() => crear_solicitud('jose.pereiro', 'permiso', '2026-12-28', '2027-01-04', null), 'RECHAZO: Una solicitud no puede');
caso('José, fecha de fin anterior a la de inicio',
     fn() => crear_solicitud('jose.pereiro', 'permiso', '2026-12-10', '2026-12-01', null), 'RECHAZO: La fecha de fin');

echo "\n== Solapes y saldo\n";
caso('José, vacaciones 28-30/12/2026, solapan con las del caso 1',
     fn() => crear_solicitud('jose.pereiro', 'vacaciones', '2026-12-28', '2026-12-30', null), 'RECHAZO: Ya tienes');
caso('Carlos (24x7), asuntos propios 18-19/11/2026, solapan con su solicitud pendiente',
     fn() => crear_solicitud('carlos.ruiz', 'asuntos_propios', '2026-11-18', '2026-11-19', null), 'RECHAZO: Ya tienes');
caso('José, vacaciones 2/11-4/12/2026 (25 laborables) con 18 disponibles',
     fn() => crear_solicitud('jose.pereiro', 'vacaciones', '2026-11-02', '2026-12-04', null), 'RECHAZO: Saldo insuficiente');
caso('Saldo de José tras el caso 1: 24 - 6',
     fn() => disponibles('jose.pereiro', 2026), 'OK 18');

echo "\n== Cambios de estado\n";
caso('Ana intenta cancelar una solicitud de Carlos',
     fn() => cancelar_solicitud($GLOBALS['v_carlos'], 'ana.lopez'), 'RECHAZO: Solo puedes');
caso('Carlos cancela su solicitud pendiente: libera 5 días',
     fn() => (cancelar_solicitud($GLOBALS['v_carlos'], 'carlos.ruiz') ? 'vuelven al saldo: ' : '') . 'saldo ' . disponibles('carlos.ruiz', 2026),
     'OK vuelven al saldo: saldo 24');
caso('Carlos intenta cancelarla otra vez',
     fn() => cancelar_solicitud($GLOBALS['v_carlos'], 'carlos.ruiz'), 'RECHAZO: La solicitud ya');
caso('José deniega la solicitud de Ana sin motivo',
     fn() => decidir_solicitud($GLOBALS['v_ana'], 'jose.pereiro', 'denegada', ''), 'RECHAZO: Indica el motivo');
caso('José aprueba la solicitud de Ana',
     fn() => decidir_solicitud($GLOBALS['v_ana'], 'jose.pereiro', 'aprobada', null) ?? 'aprobada', 'OK aprobada');
caso('José aprueba su propia solicitud (autoaprobación permitida)',
     fn() => decidir_solicitud($GLOBALS['v_jose'], 'jose.pereiro', 'aprobada', null) ?? 'aprobada', 'OK aprobada');
caso('Historial de la solicitud de Ana: creación y aprobación',
     fn() => implode(', ', db()->query("SELECT CONCAT(COALESCE(estado_anterior, '-'), '>', estado_nuevo, ' por ', uid_actor)
                                       FROM historial_solicitudes WHERE id_solicitud = {$GLOBALS['v_ana']} ORDER BY id_historial")
                                ->fetchAll(PDO::FETCH_COLUMN)), 'OK ->pendiente por ana.lopez, pendiente>aprobada por jose.pereiro');

echo "\n== Arrastre (2027, fecha límite 31/03/2027)\n";
// En el portal el saldo de 2027 no existe hasta enero. Aquí se crea antes, sin pasar
// por actualizar_empleado, solo para probar el reparto del arrastre.
crear_saldo_si_falta('jose.pereiro', 2027);
crear_saldo_si_falta('ana.lopez', 2027);
$db->exec("UPDATE saldos SET dias_asignados = 24, dias_arrastrados = 18
           WHERE anio = 2027 AND uid IN ('jose.pereiro', 'ana.lopez')");
caso('José, vacaciones de 2027 sin festivos de 2027 cargados',
     fn() => crear_solicitud('jose.pereiro', 'vacaciones', '2027-03-29', '2027-04-02', null), 'RECHAZO: El calendario');
$db->exec("INSERT INTO festivos (fecha, descripcion, ambito) VALUES
           ('2027-01-01', 'Año Nuevo', 'nacional'), ('2027-01-06', 'Epifanía del Señor', 'nacional'),
           ('2027-03-25', 'Jueves Santo', 'autonomico'), ('2027-03-26', 'Viernes Santo', 'nacional')");
caso('José, 29/3-2/4/2027 (5 laborables, 3 antes del límite): 3 de arrastre',
     fn() => dias_de(crear_solicitud('jose.pereiro', 'vacaciones', '2027-03-29', '2027-04-02', null)), 'OK');
caso('Ana (24x7), 29/3-4/4/2027 con 6 días de turno, sin desglose',
     fn() => crear_solicitud('ana.lopez', 'vacaciones', '2027-03-29', '2027-04-04', null, 6), 'RECHAZO: La solicitud cruza');
caso('Ana (24x7), mismo periodo con 2 de sus 6 días antes del límite',
     fn() => dias_de(crear_solicitud('ana.lopez', 'vacaciones', '2027-03-29', '2027-04-04', null, 6, 2)), 'OK');
caso('José, 26 días en julio-agosto de 2027: le quedan 22 propios y el arrastre caduca en marzo',
     fn() => crear_solicitud('jose.pereiro', 'vacaciones', '2027-07-01', '2027-08-05', null), 'RECHAZO: Saldo insuficiente');

echo "\n== Cambio de año\n";
function arrastrados(string $uid, int $anio): int
{
    $c = db()->prepare('SELECT dias_arrastrados FROM saldos WHERE uid = ? AND anio = ?');
    $c->execute([$uid, $anio]);
    return (int) $c->fetchColumn();
}

$v_ana2 = crear_solicitud('ana.lopez', 'vacaciones', '2026-12-01', '2026-12-01', null, 1);
caso('Ana deniega en 2026: el año sigue abierto, el arrastre de 2027 no cambia (18)',
     fn() => decidir_solicitud($GLOBALS['v_ana2'], 'jose.pereiro', 'denegada', 'prueba') ?? arrastrados('ana.lopez', 2027), 'OK 18');
caso('Gestor guarda en noviembre el saldo de 2027 de Carlos',
     fn() => actualizar_empleado('carlos.ruiz', 'jose.pereiro', 1, true, 2027, 24, 0), 'RECHAZO: El saldo de 2027 se crea');
caso('Marta, sin saldo de 2027, pide en noviembre vacaciones de enero de 2027',
     fn() => crear_solicitud('marta.diaz', 'vacaciones', '2027-01-11', '2027-01-15', null), 'RECHAZO: Las vacaciones de 2027 se pueden');

$v_marta1 = crear_solicitud('marta.diaz', 'vacaciones', '2026-12-14', '2026-12-18', null);   // 5 laborables
$v_marta2 = crear_solicitud('marta.diaz', 'vacaciones', '2026-12-21', '2026-12-23', null);   // 3 laborables
$db->exec("SET timestamp = UNIX_TIMESTAMP('2027-01-04')");
crear_saldo_si_falta('marta.diaz', 2027);
caso('Marta, primer acceso de 2027: arrastra 24 - 8 solicitados',
     fn() => arrastrados('marta.diaz', 2027), 'OK 16');
caso('Vacaciones de diciembre denegadas en enero: 5 días vuelven al arrastre',
     fn() => decidir_solicitud($GLOBALS['v_marta1'], 'jose.pereiro', 'denegada', 'prueba') ?? arrastrados('marta.diaz', 2027), 'OK 21');
caso('Vacaciones de diciembre canceladas en enero: 3 días más',
     fn() => (cancelar_solicitud($GLOBALS['v_marta2'], 'marta.diaz') ? '' : 'no consumía saldo ') . arrastrados('marta.diaz', 2027), 'OK 24');
$festivo = $db->query("SELECT id_festivo FROM festivos WHERE fecha = '2026-12-08'")->fetchColumn();
declarar_festivo('marta.diaz', (int) $festivo);
$declaracion = (int) $db->lastInsertId();
caso('Festivo de diciembre validado en enero: suma 1 al arrastre',
     fn() => validar_festivo($GLOBALS['declaracion'], 'jose.pereiro', 'validado', null) ?? arrastrados('marta.diaz', 2027), 'OK 25');
caso('Gestor guarda en enero a un empleado sin saldo de 2027 con el arrastre propuesto',
     function () {
         $previsto = arrastre_previsto('carlos.ruiz', 2027);
         actualizar_empleado('carlos.ruiz', 'jose.pereiro', 1, true, 2027, 24, $previsto);
         return "$previsto = " . arrastrados('carlos.ruiz', 2027);
     }, 'OK 24 = 24');

// Otro festivo de 2026 que Marta declara en enero y nadie valida antes del 31/03/2027.
$otro = array_values(array_filter(festivos_declarables('marta.diaz'), fn($f) => str_starts_with($f['fecha'], '2026')))[0];
declarar_festivo('marta.diaz', (int) $otro['id_festivo']);
$tardia = (int) $db->lastInsertId();
$db->exec("SET timestamp = UNIX_TIMESTAMP('2027-04-05')");
caso('Abril de 2027: ya no se ofrece ningún festivo de 2026 para declarar',
     fn() => count(array_filter(festivos_declarables('marta.diaz'), fn($f) => str_starts_with($f['fecha'], '2026'))), 'OK 0');
caso('Abril de 2027: validar un festivo de 2026 declarado en enero',
     fn() => validar_festivo($GLOBALS['tardia'], 'jose.pereiro', 'validado', null), 'RECHAZO: Ha pasado la fecha límite');
caso('Abril de 2027: rechazar ese mismo festivo sí se puede',
     fn() => validar_festivo($GLOBALS['tardia'], 'jose.pereiro', 'rechazado', 'fuera de plazo') ?? 'rechazado', 'OK rechazado');

echo "\n== Saldo editado por el gestor (enero de 2027)\n";
// Al final porque, dentro de la transacción de las pruebas, un cambio rechazado no se deshace.
$db->exec("SET timestamp = UNIX_TIMESTAMP('2027-01-04')");
caso('José tiene pedidos 3 días del arrastre de 2027: el gestor lo baja a 2',
     fn() => actualizar_empleado('jose.pereiro', 'ana.lopez', 1, true, 2027, 24, 2), 'RECHAZO: El empleado ya tiene 3 días');
caso('José tiene pedidos 2 días propios: el gestor le deja 1 asignado (el arrastre lo tapaba)',
     fn() => actualizar_empleado('jose.pereiro', 'ana.lopez', 1, true, 2027, 1, 18), 'RECHAZO: Con ese saldo, al empleado le quedarían -1');

echo "\n== Avisos\n";
caso('Festivo de 2026 validado en enero: el correo habla del arrastre de 2027',
     fn() => str_contains(texto_aviso('festivo_validado', ['fecha' => '2026-12-08', 'gestor' => 'jose.pereiro'])[1],
                          'Suma un día al arrastre de 2027, que puedes usar hasta el 31/03/2027.') ? 'sí' : 'no', 'OK sí');
caso('Festivo de 2027 validado en 2027: suma al saldo de 2027',
     fn() => str_contains(texto_aviso('festivo_validado', ['fecha' => '2027-01-01', 'gestor' => 'jose.pereiro'])[1],
                          'Suma un día a tu saldo de vacaciones de 2027.') ? 'sí' : 'no', 'OK sí');

echo "\n== Rol según los grupos de FreeIPA\n";
$base = config()['ldap']['base_grupos'];
caso('pac-gestion con el DN en mayúsculas',
     fn() => rol_desde_grupos(['cn=ipausers,' . $base, strtoupper('cn=pac-gestion,' . $base)]) ?? 'ninguno', 'OK gestion');
caso('pac-gestion y pac-usuarios: manda gestión',
     fn() => rol_desde_grupos(['cn=pac-usuarios,' . $base, 'cn=pac-gestion,' . $base]) ?? 'ninguno', 'OK gestion');
caso('Solo pac-usuarios',
     fn() => rol_desde_grupos(['cn=ipausers,' . $base, 'cn=pac-usuarios,' . $base]) ?? 'ninguno', 'OK usuarios');
caso('Solo ipausers: sin acceso',
     fn() => rol_desde_grupos(['cn=ipausers,' . $base]) ?? 'ninguno', 'OK ninguno');
caso('Grupo de nombre parecido o de otra base: sin acceso',
     fn() => rol_desde_grupos(['cn=pac-gestion-antiguo,' . $base, 'cn=pac-gestion,cn=groups,dc=otro,dc=internal']) ?? 'ninguno', 'OK ninguno');

$db->rollBack();
echo "\n$n casos, $fallos no coinciden con lo esperado. Transacción deshecha: no se ha modificado ningún dato.\n";

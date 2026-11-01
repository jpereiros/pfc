<?php
// Pruebas de los informes (apartado 4.6). Se ejecuta en el contenedor web:
//   podman exec pac-web php /var/www/html/pruebas/informes.php
// No modifica datos: solo lee de la base de datos.
require_once dirname(__DIR__) . '/includes/arranque.php';
require_once PAC_RAIZ . '/includes/informes.php';

function mostrar(string $titulo, array $errores): void
{
    echo $titulo, ': ', $errores ? "NO VÁLIDO\n   - " . implode("\n   - ", $errores) : 'válido', "\n";
}

$mensual = informe_mensual(2026, 12, 'jose.pereiro');
mostrar('Informe mensual 12/2026', validar_informe($mensual));
$empleado = informe_empleado('ana.lopez', 2026, 'jose.pereiro');
mostrar('Informe anual de ana.lopez 2026', validar_informe($empleado));

echo "\n== XML del informe mensual\n", $mensual->saveXML();

// Se manipula una copia del informe de Ana para comprobar que el esquema detecta errores.
echo "\n== Informes manipulados (deben ser rechazados)\n";
$x = new DOMXPath($m = clone $empleado);
$x->query('//solicitud')->item(0)->setAttribute('estado', 'borrada');
mostrar('Estado que no existe', validar_informe($m));

$x = new DOMXPath($m = clone $empleado);
$x->query('//solicitud/dias')->item(0)->nodeValue = '0';
mostrar('Solicitud de 0 días', validar_informe($m));

$x = new DOMXPath($m = clone $empleado);
$x->query('//solicitud/inicio')->item(0)->nodeValue = '31/12/2026';
mostrar('Fecha con formato incorrecto', validar_informe($m));

$x = new DOMXPath($m = clone $empleado);
$n = $x->query('//empleado/email')->item(0);
$n->parentNode->removeChild($n);
mostrar('Falta el correo del empleado', validar_informe($m));

$x = new DOMXPath($m = clone $mensual);
$a = $x->query('//ausencia')->item(0);
$a->parentNode->appendChild($a->cloneNode(true));
mostrar('Ausencia duplicada en el mensual', validar_informe($m));

<?php
// Avisos por correo. En la Fase 4 solo se registran en el log;
// en la Fase 5 esta función enviará el correo con PHPMailer a través de Postfix,
// sin cambiar las páginas que la llaman.
function notificar(string $evento, string $para, array $datos = []): void
{
    $detalle = http_build_query($datos, '', ' ');
    error_log("PAC aviso: evento=$evento para=$para $detalle");
}

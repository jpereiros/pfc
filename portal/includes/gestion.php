<?php
// Utilidades comunes de las páginas de gestión.

function menu_gestion(string $actual): void
{
    $enlaces = ['/gestion.php' => 'Solicitudes', '/festivos_validar.php' => 'Festivos trabajados',
                '/empleados_gestion.php' => 'Empleados', '/informe.php' => 'Informes'];
    echo '<nav class="submenu">';
    foreach ($enlaces as $url => $texto) {
        echo $url === $actual
            ? '<strong>' . e($texto) . '</strong>'
            : '<a href="' . e($url) . '">' . e($texto) . '</a>';
    }
    echo '</nav>';
}

function fecha_es(?string $f, bool $hora = false): string
{
    return $f ? (new DateTimeImmutable($f))->format($hora ? 'd/m/Y H:i' : 'd/m/Y') : '';
}

// Lee un parámetro GET que debe estar en una lista de valores permitidos.
function filtro(string $nombre, array $permitidos, string $defecto): string
{
    $v = (string) ($_GET[$nombre] ?? $defecto);
    return in_array($v, $permitidos, true) ? $v : $defecto;
}

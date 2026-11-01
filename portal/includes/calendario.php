<?php
// Cómputo de días de una ausencia.
//   - Tipos en días naturales (baja médica, permiso): todos los días del periodo.
//   - Tipos en días laborables (vacaciones, asuntos propios, formación):
//       * grupos 'lunes_viernes' (8x5, 24x5) y empleados sin grupo:
//         de lunes a viernes, sin los festivos de la tabla festivos;
//       * grupos 'cuadrante' (24x7): los días de turno que indica el empleado.

class ReglaException extends RuntimeException {}   // error que se muestra al usuario

function fecha_valida(string $f): ?DateTimeImmutable
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $f);
    return ($d && $d->format('Y-m-d') === $f) ? $d : null;
}

function dias_naturales(DateTimeImmutable $ini, DateTimeImmutable $fin): int
{
    return $ini->diff($fin)->days + 1;
}

// Festivos activos entre dos fechas, como ['2026-12-08' => true, ...]
function festivos_entre(DateTimeImmutable $ini, DateTimeImmutable $fin): array
{
    $c = db()->prepare('SELECT fecha FROM festivos WHERE activo = 1 AND fecha BETWEEN ? AND ?');
    $c->execute([$ini->format('Y-m-d'), $fin->format('Y-m-d')]);
    return array_fill_keys($c->fetchAll(PDO::FETCH_COLUMN), true);
}

// Sin festivos cargados para un año, cualquier festivo se contaría como
// laborable: se rechaza la solicitud en lugar de calcular mal.
function exigir_festivos_cargados(int $anio): void
{
    $c = db()->prepare('SELECT COUNT(*) FROM festivos WHERE YEAR(fecha) = ?');
    $c->execute([$anio]);
    if ((int) $c->fetchColumn() === 0) {
        throw new ReglaException("El calendario de festivos de $anio aún no está cargado. Contacta con un gestor.");
    }
}

function dias_lunes_viernes(DateTimeImmutable $ini, DateTimeImmutable $fin): int
{
    $festivos = festivos_entre($ini, $fin);
    $dias = 0;
    for ($d = $ini; $d <= $fin; $d = $d->modify('+1 day')) {
        if ((int) $d->format('N') <= 5 && !isset($festivos[$d->format('Y-m-d')])) {
            $dias++;
        }
    }
    return $dias;
}

// Días computables de una solicitud. $dias_turno solo se usa en 24x7.
function dias_computables(DateTimeImmutable $ini, DateTimeImmutable $fin,
                          string $computo, ?string $calendario, ?int $dias_turno): int
{
    $naturales = dias_naturales($ini, $fin);

    if ($computo === 'naturales') {
        return $naturales;
    }
    if ($calendario === 'cuadrante') {
        if ($dias_turno === null || $dias_turno < 1 || $dias_turno > $naturales) {
            throw new ReglaException("Indica cuántos días de turno tienes en ese periodo (entre 1 y $naturales).");
        }
        return $dias_turno;
    }
    exigir_festivos_cargados((int) $ini->format('Y'));
    return dias_lunes_viernes($ini, $fin);
}

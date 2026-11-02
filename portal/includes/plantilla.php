<?php
// Cabecera y pie comunes. Sin estilos ni scripts en línea: la CSP del
// servidor (default-src 'self') solo admite recursos propios externos.

function cabecera(string $titulo): void
{
    $usuario = usuario_actual();
    ?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($titulo) ?> · Portal de Asistencias</title>
    <link rel="stylesheet" href="/css/pac.css">
</head>
<body>
<header class="barra">
    <span class="marca">Portal de Asistencias</span>
    <?php if ($usuario): ?>
    <nav>
        <a href="/inicio.php">Inicio</a>
        <?php if (es_gestor()): ?><a href="/gestion.php">Gestión</a><?php endif; ?>
        <span class="usuario"><?= e($usuario['nombre']) ?></span>
        <form method="post" action="/logout.php" class="en-linea">
            <?= csrf_campo() ?>
            <button type="submit">Salir</button>
        </form>
    </nav>
    <?php endif; ?>
</header>
<main>
<h1><?= e($titulo) ?></h1>
<?php foreach (flashes() as $m): ?>
<p class="<?= in_array($m['tipo'], ['ok', 'aviso'], true) ? $m['tipo'] : 'error' ?>"><?= e($m['texto']) ?></p>
<?php endforeach; ?>
    <?php
}

function pie(): void
{
    ?>
</main>
</body>
</html>
    <?php
}

<?php
// Configuración del portal PAC.
// No contiene secretos: la contraseña de MariaDB llega como secreto de Podman.
return [
    'ldap' => [
        'uri'            => 'ldaps://core.pac.internal',
        'base_usuarios'  => 'cn=users,cn=accounts,dc=pac,dc=internal',
        'base_grupos'    => 'cn=groups,cn=accounts,dc=pac,dc=internal',
        'grupo_gestion'  => 'pac-gestion',
        'grupo_usuarios' => 'pac-usuarios',
        'timeout'        => 5,        // segundos para conectar con FreeIPA
    ],
    'db' => [
        'dsn'     => 'mysql:host=127.0.0.1;dbname=pacdb;charset=utf8mb4',
        'usuario' => 'pac_app',
        'secreto' => '/run/secrets/pac_db_app',
    ],
    'portal' => [
        'saldo_inicial'      => 24,   // días laborables, según el convenio de referencia
        'sesion_inactividad' => 1800, // segundos (30 minutos)
    ],
];

-- =====================================================================
-- Portal de Asistencias Centralizado (PAC)
-- 02-datos-prueba.sql: datos iniciales de prueba
--
-- Los empleados son los usuarios ya creados en FreeIPA (Fase 2).
-- En producción, los empleados se crean solos en su primer acceso al
-- portal; aquí se cargan para poder probar desde el primer día.
--
-- Festivos: datos de prueba de 2026, más los dos festivos de empresa.
-- Saldos y días de las solicitudes, en días laborables.
-- =====================================================================

USE pacdb;

-- Catálogos ------------------------------------------------------------
-- Grupos de turno del departamento
INSERT INTO grupos_turno (nombre, calendario) VALUES
    ('24x7', 'cuadrante'),
    ('24x5', 'lunes_viernes'),
    ('8x5',  'lunes_viernes');

INSERT INTO tipos_ausencia (codigo, nombre, consume_saldo, computo) VALUES
    ('vacaciones',      'Vacaciones',         TRUE,  'laborables'),
    ('asuntos_propios', 'Asuntos propios',    FALSE, 'laborables'),
    ('baja_medica',     'Baja médica',        FALSE, 'naturales'),
    ('permiso',         'Permiso retribuido', FALSE, 'naturales'),
    ('formacion',       'Formación',          FALSE, 'laborables');

INSERT INTO ejercicios (anio, fecha_limite_arrastre) VALUES
    (2026, '2026-03-31'),
    (2027, '2027-03-31');

INSERT INTO festivos (fecha, descripcion, ambito) VALUES
    ('2026-01-01', 'Año Nuevo',                             'nacional'),
    ('2026-01-06', 'Epifanía del Señor',                    'nacional'),
    ('2026-04-02', 'Jueves Santo',                          'autonomico'),
    ('2026-04-03', 'Viernes Santo',                         'nacional'),
    ('2026-05-01', 'Fiesta del Trabajo',                    'nacional'),
    ('2026-07-25', 'Día Nacional de Galicia',               'autonomico'),
    ('2026-08-15', 'Asunción de la Virgen',                 'nacional'),
    ('2026-10-12', 'Fiesta Nacional de España',             'nacional'),
    ('2026-12-08', 'Inmaculada Concepción',                 'nacional'),
    ('2026-12-24', 'Nochebuena',                            'empresa'),
    ('2026-12-25', 'Natividad del Señor',                   'nacional'),
    ('2026-12-31', 'Nochevieja',                            'empresa');

-- Empleados (usuarios de FreeIPA) ----------------------------------------
-- Ana y Carlos: 24x7 (días por cuadrante); Marta: 24x5; José: 8x5
INSERT INTO empleados (uid, nombre, apellidos, email, rol, id_grupo_turno, fecha_alta) VALUES
    ('ana.lopez',    'Ana',    'López',   'ana.lopez@pac.internal',    'usuarios', 1, '2025-02-01'),
    ('carlos.ruiz',  'Carlos', 'Ruiz',    'carlos.ruiz@pac.internal',  'usuarios', 1, '2025-06-15'),
    ('marta.diaz',   'Marta',  'Díaz',    'marta.diaz@pac.internal',   'gestion',  2, '2024-09-01'),
    ('jose.pereiro', 'José',   'Pereiró', 'jose.pereiro@pac.internal', 'gestion',  3, '2024-09-01');

-- Saldos 2026: 24 días laborables; Ana arrastró 3 días de 2025 ----------
INSERT INTO saldos (uid, anio, dias_asignados, dias_arrastrados) VALUES
    ('ana.lopez',    2026, 24, 3),
    ('carlos.ruiz',  2026, 24, 0),
    ('marta.diaz',   2026, 24, 0),
    ('jose.pereiro', 2026, 24, 0);

-- Festivo trabajado: Carlos trabajó el 25 de julio y Marta lo validó ----
INSERT INTO festivos_trabajados
    (uid, id_festivo, estado, fecha_declaracion, validado_por, fecha_validacion, comentario)
VALUES
    ('carlos.ruiz',
     (SELECT id_festivo FROM festivos WHERE fecha = '2026-07-25'),
     'validado', '2026-07-27 09:10:00', 'marta.diaz', '2026-07-27 12:30:00',
     'Turno de guardia');

-- Solicitudes -------------------------------------------------------------
-- Ana y Carlos son 24x7: los días son los de turno afectados que indicaron.
-- 1. Ana, 23-25 de marzo: 3 días, todos del arrastre (antes del 31 de marzo)
-- 2. Ana, 3-14 de agosto: 10 días de turno, vacaciones aprobadas
-- 3. Ana, 2 de octubre: asuntos propios, 1 día (no consume saldo)
-- 4. Carlos, 16-20 de noviembre: 5 días, vacaciones pendientes (ya reservan saldo)
-- 5. Carlos, 7-18 de septiembre: 10 días, vacaciones denegadas (no consumen saldo)
INSERT INTO solicitudes
    (uid, id_tipo, fecha_inicio, fecha_fin, dias, dias_arrastre, motivo, estado, fecha_solicitud)
VALUES
    ('ana.lopez',   1, '2026-03-23', '2026-03-25',  3, 3, 'Días pendientes de 2025', 'aprobada',  '2026-03-02 10:00:00'),
    ('ana.lopez',   1, '2026-08-03', '2026-08-14', 10, 0, 'Vacaciones de verano',    'aprobada',  '2026-05-12 08:45:00'),
    ('ana.lopez',   2, '2026-10-02', '2026-10-02',  1, 0, 'Gestión personal',        'aprobada',  '2026-09-25 16:20:00'),
    ('carlos.ruiz', 1, '2026-11-16', '2026-11-20',  5, 0, 'Viaje familiar',          'pendiente', '2026-10-20 11:05:00'),
    ('carlos.ruiz', 1, '2026-09-07', '2026-09-18', 10, 0, 'Vacaciones',              'denegada',  '2026-08-20 09:30:00');

INSERT INTO historial_solicitudes
    (id_solicitud, estado_anterior, estado_nuevo, uid_actor, comentario, fecha)
VALUES
    (1, NULL,        'pendiente', 'ana.lopez',    NULL,                                '2026-03-02 10:00:00'),
    (1, 'pendiente', 'aprobada',  'marta.diaz',   NULL,                                '2026-03-03 09:15:00'),
    (2, NULL,        'pendiente', 'ana.lopez',    NULL,                                '2026-05-12 08:45:00'),
    (2, 'pendiente', 'aprobada',  'jose.pereiro', NULL,                                '2026-05-13 10:00:00'),
    (3, NULL,        'pendiente', 'ana.lopez',    NULL,                                '2026-09-25 16:20:00'),
    (3, 'pendiente', 'aprobada',  'marta.diaz',   NULL,                                '2026-09-26 08:30:00'),
    (4, NULL,        'pendiente', 'carlos.ruiz',  NULL,                                '2026-10-20 11:05:00'),
    (5, NULL,        'pendiente', 'carlos.ruiz',  NULL,                                '2026-08-20 09:30:00'),
    (5, 'pendiente', 'denegada',  'marta.diaz',   'Coincide con el cierre trimestral', '2026-08-21 13:00:00');

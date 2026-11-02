-- =====================================================================
-- Portal de Asistencias Centralizado (PAC)
-- 01-esquema.sql: tablas y vista de saldo de la base de datos pacdb
--
-- Se ejecuta automáticamente en el primer arranque del contenedor
-- MariaDB (/docker-entrypoint-initdb.d). La base de datos y el usuario
-- de la aplicación los crea el propio contenedor a partir de las
-- variables MARIADB_DATABASE y MARIADB_USER.
--
-- Reglas:
--   * Hay un único departamento, organizado en grupos según el tipo de
--     turno (24x7, 24x5, 8x5). El grupo decide cómo se cuentan los días
--     laborables de una ausencia y sirve para filtros e informes.
--   * Las vacaciones se cuentan en días laborables, según el convenio de
--     referencia. Cada tipo de ausencia indica si cuenta en días
--     laborables o naturales (tipos_ausencia.computo).
--   * Días laborables:
--       - grupos con calendario 'lunes_viernes' (8x5 y 24x5): de lunes a
--         viernes, sin los festivos de la tabla festivos. Los calcula
--         el portal.
--       - grupos con calendario 'cuadrante' (24x7): el empleado indica
--         los días de turno afectados y el gestor los comprueba al
--         aprobar.
--     El portal guarda el resultado en solicitudes.dias al solicitar.
--   * Solo los tipos con consume_saldo = 1 (vacaciones) descuentan saldo.
--     Los días se reservan al solicitar y se liberan al denegar o cancelar.
--   * Cada empleado tiene un saldo por año, asignado por un gestor.
--   * Los días no disfrutados pasan al año siguiente y caducan en la
--     fecha límite fijada para ese año (tabla ejercicios).
--   * Un festivo trabajado, declarado por el empleado y validado por un
--     gestor, suma un día al saldo del año del festivo.
--   * Una solicitud no puede cruzar de un año a otro.
-- =====================================================================

USE pacdb;

-- ---------------------------------------------------------------------
-- Grupos de turno del departamento (24x7, 24x5, 8x5)
--   calendario: cómo se cuentan los días laborables de sus ausencias
-- ---------------------------------------------------------------------
CREATE TABLE grupos_turno (
    id_grupo_turno SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    nombre         VARCHAR(80)       NOT NULL,
    calendario     ENUM('lunes_viernes', 'cuadrante') NOT NULL DEFAULT 'lunes_viernes',
    activo         BOOLEAN           NOT NULL DEFAULT TRUE,
    CONSTRAINT pk_grupos_turno PRIMARY KEY (id_grupo_turno),
    CONSTRAINT uq_grupos_turno_nombre UNIQUE (nombre)
) ENGINE = InnoDB;

-- ---------------------------------------------------------------------
-- Empleados: el registro se crea en el primer acceso al portal con los
-- datos de FreeIPA. La clave es el uid de LDAP.
-- El grupo de turno queda vacío hasta que lo asigna un gestor; mientras
-- tanto, el portal cuenta los días de lunes a viernes.
-- El rol se copia de los grupos de FreeIPA en cada acceso. Sirve para saber
-- a quién avisar por correo; el control de acceso lo hace siempre la sesión.
-- ---------------------------------------------------------------------
CREATE TABLE empleados (
    uid             VARCHAR(64)       NOT NULL,
    nombre          VARCHAR(60)       NOT NULL,
    apellidos       VARCHAR(100)      NOT NULL,
    email           VARCHAR(254)      NOT NULL,
    rol             ENUM('gestion', 'usuarios') NOT NULL DEFAULT 'usuarios',
    id_grupo_turno  SMALLINT UNSIGNED NULL,
    fecha_alta      DATE              NOT NULL DEFAULT (CURRENT_DATE),
    activo          BOOLEAN           NOT NULL DEFAULT TRUE,
    CONSTRAINT pk_empleados PRIMARY KEY (uid),
    CONSTRAINT uq_empleados_email UNIQUE (email),
    CONSTRAINT fk_empleados_grupo_turno FOREIGN KEY (id_grupo_turno)
        REFERENCES grupos_turno (id_grupo_turno)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE = InnoDB;

-- ---------------------------------------------------------------------
-- Ejercicios (años): fecha límite para usar los días arrastrados del
-- año anterior. La fija un gestor cada año.
-- ---------------------------------------------------------------------
CREATE TABLE ejercicios (
    anio                  SMALLINT UNSIGNED NOT NULL,
    fecha_limite_arrastre DATE              NOT NULL,
    CONSTRAINT pk_ejercicios PRIMARY KEY (anio),
    CONSTRAINT ck_ejercicios_limite CHECK (YEAR(fecha_limite_arrastre) = anio)
) ENGINE = InnoDB;

-- ---------------------------------------------------------------------
-- Saldo anual de vacaciones de cada empleado, en días laborables
-- ---------------------------------------------------------------------
CREATE TABLE saldos (
    uid              VARCHAR(64)       NOT NULL,
    anio             SMALLINT UNSIGNED NOT NULL,
    dias_asignados   SMALLINT UNSIGNED NOT NULL,
    dias_arrastrados SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    CONSTRAINT pk_saldos PRIMARY KEY (uid, anio),
    CONSTRAINT fk_saldos_empleado FOREIGN KEY (uid)
        REFERENCES empleados (uid) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_saldos_ejercicio FOREIGN KEY (anio)
        REFERENCES ejercicios (anio) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE = InnoDB;

-- ---------------------------------------------------------------------
-- Tipos de ausencia
--   computo: si sus días se cuentan laborables o naturales
-- ---------------------------------------------------------------------
CREATE TABLE tipos_ausencia (
    id_tipo       TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
    codigo        VARCHAR(20)      NOT NULL,
    nombre        VARCHAR(60)      NOT NULL,
    consume_saldo BOOLEAN          NOT NULL DEFAULT FALSE,
    computo       ENUM('laborables', 'naturales') NOT NULL DEFAULT 'laborables',
    activo        BOOLEAN          NOT NULL DEFAULT TRUE,
    CONSTRAINT pk_tipos_ausencia PRIMARY KEY (id_tipo),
    CONSTRAINT uq_tipos_ausencia_codigo UNIQUE (codigo)
) ENGINE = InnoDB;

-- ---------------------------------------------------------------------
-- Calendario único de festivos, incluidos los propios de la empresa
-- ---------------------------------------------------------------------
CREATE TABLE festivos (
    id_festivo  SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fecha       DATE              NOT NULL,
    descripcion VARCHAR(100)      NOT NULL,
    ambito      ENUM('nacional', 'autonomico', 'local', 'empresa') NOT NULL,
    activo      BOOLEAN           NOT NULL DEFAULT TRUE,
    CONSTRAINT pk_festivos PRIMARY KEY (id_festivo),
    CONSTRAINT uq_festivos_fecha UNIQUE (fecha)
) ENGINE = InnoDB;

-- ---------------------------------------------------------------------
-- Festivos trabajados: los declara el empleado y los valida un gestor.
-- Solo los validados suman un día al saldo.
-- ---------------------------------------------------------------------
CREATE TABLE festivos_trabajados (
    id_festivo_trabajado INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    uid                  VARCHAR(64)       NOT NULL,
    id_festivo           SMALLINT UNSIGNED NOT NULL,
    estado               ENUM('pendiente', 'validado', 'rechazado') NOT NULL DEFAULT 'pendiente',
    fecha_declaracion    DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    validado_por         VARCHAR(64)       NULL,
    fecha_validacion     DATETIME          NULL,
    comentario           VARCHAR(255)      NULL,
    CONSTRAINT pk_festivos_trabajados PRIMARY KEY (id_festivo_trabajado),
    -- un mismo festivo no puede contar dos veces para la misma persona
    CONSTRAINT uq_festivos_trabajados UNIQUE (uid, id_festivo),
    -- uid y validado_por usan ON UPDATE RESTRICT: MariaDB no permite una
    -- CHECK sobre columnas con claves foráneas en cascada (error 1901)
    CONSTRAINT fk_ft_empleado FOREIGN KEY (uid)
        REFERENCES empleados (uid) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_ft_festivo FOREIGN KEY (id_festivo)
        REFERENCES festivos (id_festivo) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_ft_validador FOREIGN KEY (validado_por)
        REFERENCES empleados (uid) ON UPDATE RESTRICT ON DELETE RESTRICT,
    -- nadie valida sus propios festivos
    CONSTRAINT ck_ft_no_autovalidacion CHECK (validado_por IS NULL OR validado_por <> uid),
    -- validado o rechazado implica quién y cuándo
    CONSTRAINT ck_ft_validacion CHECK (
        estado = 'pendiente'
        OR (validado_por IS NOT NULL AND fecha_validacion IS NOT NULL)
    )
) ENGINE = InnoDB;

-- ---------------------------------------------------------------------
-- Solicitudes de ausencia
--   dias          : días computados según el tipo (laborables o
--                   naturales) y el calendario del grupo. Los calcula
--                   o los recoge el portal al solicitar y se guardan:
--                   un festivo añadido después no altera solicitudes
--                   ya hechas.
--   anio          : año de la solicitud, calculado
--   dias_arrastre : cuántos de esos días salen del saldo arrastrado del
--                   año anterior (lo calcula el portal al solicitar)
-- ---------------------------------------------------------------------
CREATE TABLE solicitudes (
    id_solicitud    INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    uid             VARCHAR(64)       NOT NULL,
    id_tipo         TINYINT UNSIGNED  NOT NULL,
    fecha_inicio    DATE              NOT NULL,
    fecha_fin       DATE              NOT NULL,
    dias            SMALLINT UNSIGNED NOT NULL,
    anio            SMALLINT AS (YEAR(fecha_inicio)) STORED,
    dias_arrastre   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    motivo          VARCHAR(255)      NULL,
    estado          ENUM('pendiente', 'aprobada', 'denegada', 'cancelada') NOT NULL DEFAULT 'pendiente',
    fecha_solicitud DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_solicitudes PRIMARY KEY (id_solicitud),
    CONSTRAINT fk_solicitudes_empleado FOREIGN KEY (uid)
        REFERENCES empleados (uid) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_solicitudes_tipo FOREIGN KEY (id_tipo)
        REFERENCES tipos_ausencia (id_tipo) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT ck_solicitudes_fechas CHECK (fecha_fin >= fecha_inicio),
    -- no se permiten solicitudes que crucen de año
    CONSTRAINT ck_solicitudes_mismo_anio CHECK (YEAR(fecha_inicio) = YEAR(fecha_fin)),
    -- al menos un día y nunca más que los días naturales del periodo
    CONSTRAINT ck_solicitudes_dias CHECK (dias BETWEEN 1 AND DATEDIFF(fecha_fin, fecha_inicio) + 1),
    CONSTRAINT ck_solicitudes_arrastre CHECK (dias_arrastre <= dias),
    INDEX ix_solicitudes_uid_fechas (uid, fecha_inicio, fecha_fin),
    INDEX ix_solicitudes_estado (estado)
) ENGINE = InnoDB;

-- ---------------------------------------------------------------------
-- Historial de cambios de estado: quién, cuándo y por qué.
-- La aplicación solo puede insertar y consultar (ver 03-permisos.sql).
-- ---------------------------------------------------------------------
CREATE TABLE historial_solicitudes (
    id_historial    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    id_solicitud    INT UNSIGNED NOT NULL,
    estado_anterior ENUM('pendiente', 'aprobada', 'denegada', 'cancelada') NULL,  -- NULL = creación
    estado_nuevo    ENUM('pendiente', 'aprobada', 'denegada', 'cancelada') NOT NULL,
    uid_actor       VARCHAR(64)  NOT NULL,
    comentario      VARCHAR(255) NULL,
    fecha           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT pk_historial_solicitudes PRIMARY KEY (id_historial),
    CONSTRAINT fk_historial_solicitud FOREIGN KEY (id_solicitud)
        REFERENCES solicitudes (id_solicitud) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_historial_actor FOREIGN KEY (uid_actor)
        REFERENCES empleados (uid) ON UPDATE CASCADE ON DELETE RESTRICT,
    INDEX ix_historial_solicitud (id_solicitud, fecha)
) ENGINE = InnoDB;

-- ---------------------------------------------------------------------
-- Vista de saldo de vacaciones por empleado y año (días laborables).
-- El saldo se calcula, no se guarda: no puede desincronizarse.
--
--   reservados          : días de solicitudes pendientes o aprobadas de
--                         tipos que consumen saldo
--   arrastre_vigente    : días arrastrados aún no usados; valen 0 una vez
--                         pasada la fecha límite del año
--   disponibles         : asignados + compensados
--                         - (reservados - reservados_arrastre)
--                         + arrastre_vigente
-- ---------------------------------------------------------------------
CREATE VIEW v_saldo_vacaciones AS
SELECT
    s.uid,
    s.anio,
    s.dias_asignados                                   AS asignados,
    s.dias_arrastrados                                 AS arrastrados,
    e.fecha_limite_arrastre,
    COALESCE(c.compensados, 0)                         AS compensados,
    COALESCE(r.reservados, 0)                          AS reservados,
    COALESCE(r.reservados_arrastre, 0)                 AS reservados_arrastre,
    CASE
        WHEN CURRENT_DATE <= e.fecha_limite_arrastre
            THEN s.dias_arrastrados - COALESCE(r.reservados_arrastre, 0)
        ELSE 0
    END                                                AS arrastre_vigente,
    CAST(s.dias_asignados AS SIGNED)
        + COALESCE(c.compensados, 0)
        - (COALESCE(r.reservados, 0) - COALESCE(r.reservados_arrastre, 0))
        + CASE
              WHEN CURRENT_DATE <= e.fecha_limite_arrastre
                  THEN s.dias_arrastrados - COALESCE(r.reservados_arrastre, 0)
              ELSE 0
          END                                          AS disponibles
FROM saldos s
JOIN ejercicios e ON e.anio = s.anio
LEFT JOIN (
    SELECT ft.uid, YEAR(f.fecha) AS anio, COUNT(*) AS compensados
    FROM festivos_trabajados ft
    JOIN festivos f ON f.id_festivo = ft.id_festivo
    WHERE ft.estado = 'validado'
    GROUP BY ft.uid, YEAR(f.fecha)
) c ON c.uid = s.uid AND c.anio = s.anio
LEFT JOIN (
    SELECT so.uid, so.anio,
           SUM(so.dias)          AS reservados,
           SUM(so.dias_arrastre) AS reservados_arrastre
    FROM solicitudes so
    JOIN tipos_ausencia t ON t.id_tipo = so.id_tipo
    WHERE t.consume_saldo = TRUE
      AND so.estado IN ('pendiente', 'aprobada')
    GROUP BY so.uid, so.anio
) r ON r.uid = s.uid AND r.anio = s.anio;

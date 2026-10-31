-- =====================================================================
-- Portal de Asistencias Centralizado (PAC)
-- 03-permisos.sql: permisos mínimos del usuario de la aplicación
--
-- En el contenedor se crea 'pac_app'@'%' con TODOS los privilegios sobre pacdb
-- (variables MARIADB_USER / MARIADB_PASSWORD). La contraseña llega
-- como secreto de Podman y no aparece en ningún script.
-- Aquí se le retiran y se le dan solo los necesarios:
--   * Ningún DELETE: cancelar o desactivar es un cambio de estado.
--   * historial_solicitudes: solo INSERT y SELECT (registro inalterable).
--   * Sin permisos de estructura (CREATE, ALTER, DROP...).
-- =====================================================================

REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'pac_app'@'%';

-- Lectura en todas las tablas y la vista de saldo
GRANT SELECT ON pacdb.* TO 'pac_app'@'%';

-- Alta y modificación (sin borrado)
GRANT INSERT, UPDATE ON pacdb.grupos_turno         TO 'pac_app'@'%';
GRANT INSERT, UPDATE ON pacdb.empleados            TO 'pac_app'@'%';
GRANT INSERT, UPDATE ON pacdb.ejercicios           TO 'pac_app'@'%';
GRANT INSERT, UPDATE ON pacdb.saldos               TO 'pac_app'@'%';
GRANT INSERT, UPDATE ON pacdb.tipos_ausencia       TO 'pac_app'@'%';
GRANT INSERT, UPDATE ON pacdb.festivos             TO 'pac_app'@'%';
GRANT INSERT, UPDATE ON pacdb.festivos_trabajados  TO 'pac_app'@'%';
GRANT INSERT, UPDATE ON pacdb.solicitudes          TO 'pac_app'@'%';

-- Historial: solo añadir
GRANT INSERT ON pacdb.historial_solicitudes TO 'pac_app'@'%';

FLUSH PRIVILEGES;

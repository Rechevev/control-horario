-- =============================================================
--  Control horario · Migración 006
--  Motivo de la intervención: se pide al empezar, junto al cliente.
--  El trabajo efectuado sigue en descripcion y se pide al cerrar.
--  Se puede ejecutar más de una vez.
--
--  Terminal: /Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_006_motivo.sql
-- =============================================================
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fichajes' AND COLUMN_NAME = 'motivo') = 0,
  "ALTER TABLE fichajes ADD COLUMN motivo VARCHAR(500) NULL AFTER exceso_aparte",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

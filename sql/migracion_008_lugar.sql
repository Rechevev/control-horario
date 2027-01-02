-- =============================================================
--  Control horario · Migración 008
--  Partes: dónde ha sido la intervención (remoto, taller o domicilio) y
--  precio de la salida a domicilio. NULL = sin indicar.
--  Se puede ejecutar más de una vez.
--
--  Terminal: /Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_008_lugar.sql
-- =============================================================
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fichajes' AND COLUMN_NAME = 'lugar') = 0,
  "ALTER TABLE fichajes
     ADD COLUMN lugar ENUM('remoto','taller','domicilio') NULL AFTER con_parte,
     ADD COLUMN salida DECIMAL(10,2) NULL AFTER lugar",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

-- =============================================================
--  Control horario · Migración 007
--  Garantía: si se quiere un parte en FileMaker (1), no (0) o aún no se
--  ha decidido (NULL).
--  Se puede ejecutar más de una vez.
--
--  Terminal: /Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_007_parte_garantia.sql
-- =============================================================
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fichajes' AND COLUMN_NAME = 'con_parte') = 0,
  "ALTER TABLE fichajes ADD COLUMN con_parte TINYINT(1) NULL AFTER exceso_aparte",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

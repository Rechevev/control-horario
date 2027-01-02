-- =============================================================
--  Control horario · Migración 010
--  clientes.archivado = 1: quitado de la lista con «Eliminar clientes
--  locales», pero con trabajos hechos que lo necesitan. Vuelve a la lista al
--  sincronizar con FileMaker o al ficharle otra vez.
--  Se puede ejecutar más de una vez.
--
--  Terminal: /Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_010_clientes_archivados.sql
-- =============================================================
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clientes' AND COLUMN_NAME = 'archivado') = 0,
  "ALTER TABLE clientes ADD COLUMN archivado TINYINT(1) NOT NULL DEFAULT 0 AFTER activo",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

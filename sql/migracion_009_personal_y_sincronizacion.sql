-- =============================================================
--  Control horario · Migración 009
--  1. Fichajes personales: clientes.personal_de (dueño; NULL = laboral,
--     común a todos) y fichajes.personal. Lo que ya había queda como laboral.
--  2. fichajes.por_cerrar: terminados, pero sin cerrar porque su cliente
--     aún no está en FileMaker.
--  3. El nombre del cliente deja de ser único: en FileMaker puede haber dos
--     iguales y lo que los distingue es su número.
--  Se puede ejecutar más de una vez.
--
--  Terminal: /Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_009_personal_y_sincronizacion.sql
-- =============================================================
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clientes' AND COLUMN_NAME = 'personal_de') = 0,
  "ALTER TABLE clientes
     ADD COLUMN personal_de INT UNSIGNED NULL AFTER fm_bono_pedido,
     ADD KEY idx_clientes_personal (personal_de, nombre),
     ADD CONSTRAINT fk_clientes_personal FOREIGN KEY (personal_de)
       REFERENCES usuarios (id) ON DELETE RESTRICT ON UPDATE CASCADE",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clientes' AND INDEX_NAME = 'uq_clientes_nombre') > 0,
  "ALTER TABLE clientes
     DROP INDEX uq_clientes_nombre,
     ADD KEY idx_clientes_nombre (nombre)",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fichajes' AND COLUMN_NAME = 'personal') = 0,
  "ALTER TABLE fichajes
     ADD COLUMN personal TINYINT(1) NOT NULL DEFAULT 0 AFTER usuario_id,
     ADD COLUMN por_cerrar TINYINT(1) NOT NULL DEFAULT 0 AFTER salida",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

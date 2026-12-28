-- =============================================================
--  Control horario · Migración 004
--  Vínculo con FileMaker: cliente, bonos leídos y horas ya anotadas allí.
--  Se puede ejecutar más de una vez. Requiere la 003.
--
--  Terminal: /Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_004_filemaker.sql
-- =============================================================

-- fm_id: __pKCliente. fm_tarifa: tiene una tarifa plana abierta (última lectura).
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clientes' AND COLUMN_NAME = 'fm_id') = 0,
  "ALTER TABLE clientes
     ADD COLUMN fm_id INT UNSIGNED NULL AFTER cuota_mensual,
     ADD COLUMN fm_tarifa TINYINT(1) NOT NULL DEFAULT 0 AFTER fm_id,
     ADD UNIQUE KEY uq_clientes_fm (fm_id)",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

-- fm_id: registro del bono en FileMaker (NULL = bono creado solo en esta app).
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bonos' AND COLUMN_NAME = 'fm_id') = 0,
  "ALTER TABLE bonos
     ADD COLUMN fm_id INT UNSIGNED NULL AFTER activo,
     ADD COLUMN fm_leido DATETIME NULL AFTER fm_id,
     ADD UNIQUE KEY uq_bonos_fm (fm_id)",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

-- anotado = 1: estas horas ya están en una línea del bono de FileMaker.
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bono_consumos' AND COLUMN_NAME = 'anotado') = 0,
  "ALTER TABLE bono_consumos ADD COLUMN anotado TINYINT(1) NOT NULL DEFAULT 0 AFTER minutos",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

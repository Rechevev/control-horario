-- =============================================================
--  Control horario · Migración 005
--  Lo que la app escribe en FileMaker: técnico de cada usuario, bonos
--  creados desde aquí y estado de cada línea.
--  Se puede ejecutar más de una vez. Requiere la 004.
--
--  Terminal: /Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_005_filemaker_escritura.sql
-- =============================================================

-- fm_tecnico: su id en EMPLEADOS (E1, E3…).
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'usuarios' AND COLUMN_NAME = 'fm_tecnico') = 0,
  "ALTER TABLE usuarios ADD COLUMN fm_tecnico VARCHAR(10) NULL AFTER rol",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

-- fm_bono_pedido = 1: se ha pedido un bono nuevo y aún no se sabe si se creó.
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clientes' AND COLUMN_NAME = 'fm_bono_pedido') = 0,
  "ALTER TABLE clientes ADD COLUMN fm_bono_pedido TINYINT(1) NOT NULL DEFAULT 0 AFTER fm_tarifa",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

-- fm_albaran: su número en FileMaker. fm_completar = 1: lo creó la app y falta su albarán.
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bonos' AND COLUMN_NAME = 'fm_albaran') = 0,
  "ALTER TABLE bonos
     ADD COLUMN fm_albaran VARCHAR(20) NULL AFTER fm_leido,
     ADD COLUMN fm_completar TINYINT(1) NOT NULL DEFAULT 0 AFTER fm_albaran",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

-- Líneas escritas o por escribir en FileMaker. bono_id = 0: tarifa plana.
CREATE TABLE IF NOT EXISTS fm_lineas (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  fichaje_id      INT UNSIGNED NOT NULL,
  bono_id         INT UNSIGNED NOT NULL DEFAULT 0,
  fm_registro     INT UNSIGNED NULL,
  numero          VARCHAR(20) NULL,
  minutos         INT NOT NULL DEFAULT 0,
  tipo_actuacion  VARCHAR(40) NULL,
  ultima_linea    INT UNSIGNED NOT NULL DEFAULT 0,
  estado          ENUM('pendiente','enviando','hecha') NOT NULL DEFAULT 'pendiente',
  actualizado_en  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_fm_lineas (fichaje_id, bono_id),
  CONSTRAINT fk_fm_lineas_fichaje FOREIGN KEY (fichaje_id)
    REFERENCES fichajes (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

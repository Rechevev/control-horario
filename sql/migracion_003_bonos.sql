-- =============================================================
--  Control horario · Migración 003
--  Tipo de intervención (facturable, garantía, tarifa plana, bono),
--  bonos de horas y albaranes. Se puede ejecutar más de una vez.
--  Los fichajes que ya existen quedan como "facturable".
--
--  phpMyAdmin: selecciona la BD control_horario > Importar.
--  Terminal:   /Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_003_bonos.sql
-- =============================================================

-- Columnas nuevas (ADD COLUMN IF NOT EXISTS solo existe en MariaDB; así vale también en MySQL)
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fichajes' AND COLUMN_NAME = 'tipo') = 0,
  "ALTER TABLE fichajes
     ADD COLUMN tipo ENUM('facturable','garantia','tarifa_plana','bono') NOT NULL DEFAULT 'facturable' AFTER proyecto_id,
     ADD COLUMN exceso_aparte TINYINT(1) NOT NULL DEFAULT 0 AFTER tipo,
     ADD KEY idx_fichajes_tipo (tipo, inicio)",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clientes' AND COLUMN_NAME = 'tipo_habitual') = 0,
  "ALTER TABLE clientes
     ADD COLUMN tipo_habitual ENUM('facturable','garantia','tarifa_plana','bono') NULL AFTER notas,
     ADD COLUMN cuota_mensual DECIMAL(10,2) NULL AFTER tipo_habitual",
  'DO 0');
PREPARE st FROM @sql;
EXECUTE st;
DEALLOCATE PREPARE st;

-- -------------------------------------------------------------
--  Bonos de horas: del cliente, compartidos por todos los técnicos.
--  Saldo = minutos - minutos_previos - lo consumido en bono_consumos.
--  minutos_previos: lo ya gastado antes de usar esta aplicación.
--  activo = 0 => cerrado: no se le descuentan más horas.
-- -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS bonos (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  cliente_id       INT UNSIGNED NOT NULL,
  codigo           VARCHAR(30) NOT NULL,
  fecha            DATE NOT NULL,
  minutos          INT NOT NULL,
  minutos_previos  INT NOT NULL DEFAULT 0,
  importe          DECIMAL(10,2) NULL,
  notas            TEXT NULL,
  activo           TINYINT(1) NOT NULL DEFAULT 1,
  creado_por       INT UNSIGNED NULL,
  creado_en        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bonos_codigo (codigo),
  KEY idx_bonos_cliente (cliente_id, activo),
  CONSTRAINT fk_bonos_cliente FOREIGN KEY (cliente_id)
    REFERENCES clientes (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_bonos_creado_por FOREIGN KEY (creado_por)
    REFERENCES usuarios (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------
--  Horas de cada fichaje descontadas de cada bono. Un fichaje puede
--  terminar un bono y empezar el siguiente. Al borrar el fichaje,
--  sus horas vuelven al bono.
-- -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS bono_consumos (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  bono_id     INT UNSIGNED NOT NULL,
  fichaje_id  INT UNSIGNED NOT NULL,
  minutos     INT NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_consumos (bono_id, fichaje_id),
  KEY idx_consumos_fichaje (fichaje_id),
  CONSTRAINT fk_consumos_bono FOREIGN KEY (bono_id)
    REFERENCES bonos (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_consumos_fichaje FOREIGN KEY (fichaje_id)
    REFERENCES fichajes (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------
--  Albaranes: uno por bono vendido.
-- -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS albaranes (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  numero        VARCHAR(30) NOT NULL,
  cliente_id    INT UNSIGNED NOT NULL,
  bono_id       INT UNSIGNED NULL,
  fecha         DATE NOT NULL,
  concepto      VARCHAR(255) NOT NULL,
  importe       DECIMAL(10,2) NULL,
  facturado     TINYINT(1) NOT NULL DEFAULT 0,
  facturado_en  DATE NULL,
  creado_por    INT UNSIGNED NULL,
  creado_en     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_albaranes_numero (numero),
  UNIQUE KEY uq_albaranes_bono (bono_id),
  KEY idx_albaranes_cliente (cliente_id),
  CONSTRAINT fk_albaranes_cliente FOREIGN KEY (cliente_id)
    REFERENCES clientes (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_albaranes_bono FOREIGN KEY (bono_id)
    REFERENCES bonos (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_albaranes_creado_por FOREIGN KEY (creado_por)
    REFERENCES usuarios (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------
--  Último número usado por serie y año. Para continuar una numeración
--  existente, pon en "ultimo" el último número ya emitido.
-- -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS contadores (
  serie   VARCHAR(10) NOT NULL,
  anio    SMALLINT NOT NULL,
  ultimo  INT NOT NULL DEFAULT 0,
  PRIMARY KEY (serie, anio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

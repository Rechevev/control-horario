-- =============================================================
--  Control horario · Migración 002
--  Conexiones de AnyDesk detectadas por scripts/anydesk/vigilar.php.
--  La ejecuta sola scripts/anydesk/instalar.php. Se puede repetir.
-- =============================================================

-- -------------------------------------------------------------
--  Cada conexión saliente pertenece a un usuario.
--  fichaje_id NULL y descartada 0 => falta indicar el cliente.
--  fin NULL => la conexión sigue abierta.
--  Varias conexiones pueden sumarse al mismo fichaje.
-- -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS conexiones_anydesk (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  usuario_id  INT UNSIGNED NOT NULL,
  direccion   VARCHAR(190) NOT NULL,
  inicio      DATETIME NOT NULL,
  fin         DATETIME NULL,
  fichaje_id  INT UNSIGNED NULL,
  descartada  TINYINT(1) NOT NULL DEFAULT 0,
  creado_en   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_conexiones (usuario_id, direccion, inicio),
  KEY idx_conexiones_pendientes (usuario_id, descartada, fichaje_id),
  KEY idx_conexiones_fichaje (fichaje_id),
  CONSTRAINT fk_conexiones_usuario FOREIGN KEY (usuario_id)
    REFERENCES usuarios (id) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_conexiones_fichaje FOREIGN KEY (fichaje_id)
    REFERENCES fichajes (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

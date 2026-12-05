-- =============================================================
--  Plantilla Base · Esquema MySQL / MariaDB
--  No fija el nombre de la BD: así cada proyecto usa la suya.
--  1) Crea la BD (utf8mb4_unicode_ci) con el nombre de DB_NAME.
--  2) Selecciónala en phpMyAdmin > Importar este archivo, o por terminal:
--       mysql -u root -p NOMBRE_BD < sql/schema.sql
-- =============================================================

-- -------------------------------------------------------------
--  Usuarios y roles
-- -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS usuarios (
  id                     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  nombre                 VARCHAR(100) NOT NULL,
  email                  VARCHAR(190) NOT NULL,
  password_hash          VARCHAR(255) NOT NULL,
  rol                    ENUM('admin','usuario') NOT NULL DEFAULT 'usuario',
  activo                 TINYINT(1) NOT NULL DEFAULT 1,
  debe_cambiar_password  TINYINT(1) NOT NULL DEFAULT 0,
  intentos_fallidos      TINYINT UNSIGNED NOT NULL DEFAULT 0,
  bloqueado_hasta        DATETIME NULL,
  ultimo_acceso          DATETIME NULL,
  creado_en              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_usuarios_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------
--  Tabla de EJEMPLO con propietario.
--  Sirve de modelo para las tablas de cada proyecto
--  (fichajes, cuentas, movimientos…). Puedes borrarla después.
--  Regla: TODA tabla de datos lleva usuario_id + índice + FK.
-- -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notas (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  usuario_id      INT UNSIGNED NOT NULL,
  titulo          VARCHAR(150) NOT NULL,
  contenido       TEXT NULL,
  creado_en       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_notas_usuario (usuario_id),
  CONSTRAINT fk_notas_usuario FOREIGN KEY (usuario_id)
    REFERENCES usuarios (id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------
--  Administrador inicial
--  Email: admin@local.test   Contraseña: Admin1234!
--  Se obliga a cambiarla en el primer inicio de sesión.
-- -------------------------------------------------------------
INSERT INTO usuarios (nombre, email, password_hash, rol, debe_cambiar_password)
SELECT 'Administrador', 'admin@local.test',
       '$2y$10$IZRih/2bxUF9OEiX2ISRP.ZIdIWZPWkH23ZJ6TWbfWzr2H7xxQspe', 'admin', 1
WHERE NOT EXISTS (SELECT 1 FROM usuarios WHERE email = 'admin@local.test');

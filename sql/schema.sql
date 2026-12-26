-- =============================================================
--  Control horario · Esquema completo MySQL / MariaDB (instalación nueva)
--  Si ya tienes la BD de la plantilla, usa migracion_001_control_horario.sql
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
--  Clientes: catálogo COMPARTIDO por todos los usuarios.
--  No tiene usuario_id de propietario (no es dato privado);
--  creado_por solo registra quién lo dio de alta.
-- -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS clientes (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  nombre          VARCHAR(190) NOT NULL,
  nif             VARCHAR(20)  NULL,
  email           VARCHAR(190) NULL,
  telefono        VARCHAR(40)  NULL,
  notas           TEXT NULL,
  activo          TINYINT(1) NOT NULL DEFAULT 1,
  creado_por      INT UNSIGNED NULL,
  creado_en       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_clientes_nombre (nombre),
  KEY idx_clientes_nif (nif),
  KEY idx_clientes_activo (activo),
  CONSTRAINT fk_clientes_creado_por FOREIGN KEY (creado_por)
    REFERENCES usuarios (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------
--  Proyectos de cada cliente (opcionales en el fichaje).
--  También compartidos: el total de horas del proyecto suma las
--  de todos los usuarios.
-- -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS proyectos (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  cliente_id      INT UNSIGNED NOT NULL,
  nombre          VARCHAR(190) NOT NULL,
  coste_hora      DECIMAL(10,2) NULL,
  activo          TINYINT(1) NOT NULL DEFAULT 1,
  creado_por      INT UNSIGNED NULL,
  creado_en       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_proyectos_cliente_nombre (cliente_id, nombre),
  CONSTRAINT fk_proyectos_cliente FOREIGN KEY (cliente_id)
    REFERENCES clientes (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_proyectos_creado_por FOREIGN KEY (creado_por)
    REFERENCES usuarios (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------
--  Fichajes: pertenecen a cada usuario (usuario_id + FK).
--  fin = NULL  => temporizador en marcha.
--  coste_hora se copia del proyecto al fichar (se puede cambiar),
--  así el importe no cambia si luego se modifica la tarifa.
-- -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS fichajes (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  usuario_id      INT UNSIGNED NOT NULL,
  cliente_id      INT UNSIGNED NOT NULL,
  proyecto_id     INT UNSIGNED NULL,
  descripcion     TEXT NULL,
  inicio          DATETIME NOT NULL,
  fin             DATETIME NULL,
  coste_hora      DECIMAL(10,2) NULL,
  facturado       TINYINT(1) NOT NULL DEFAULT 0,
  facturado_en    DATE NULL,
  creado_en       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_fichajes_usuario_inicio (usuario_id, inicio),
  KEY idx_fichajes_usuario_activo (usuario_id, fin),
  KEY idx_fichajes_cliente (cliente_id),
  KEY idx_fichajes_proyecto (proyecto_id),
  CONSTRAINT fk_fichajes_usuario FOREIGN KEY (usuario_id)
    REFERENCES usuarios (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_fichajes_cliente FOREIGN KEY (cliente_id)
    REFERENCES clientes (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_fichajes_proyecto FOREIGN KEY (proyecto_id)
    REFERENCES proyectos (id) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------
--  Conexiones de AnyDesk (opcional, ver scripts/anydesk).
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

-- -------------------------------------------------------------
--  Administrador inicial
--  Email: admin@local.test   Contraseña: Admin1234!
--  Se obliga a cambiarla en el primer inicio de sesión.
-- -------------------------------------------------------------
INSERT INTO usuarios (nombre, email, password_hash, rol, debe_cambiar_password)
SELECT 'Administrador', 'admin@local.test',
       '$2y$10$IZRih/2bxUF9OEiX2ISRP.ZIdIWZPWkH23ZJ6TWbfWzr2H7xxQspe', 'admin', 1
WHERE NOT EXISTS (SELECT 1 FROM usuarios WHERE email = 'admin@local.test');

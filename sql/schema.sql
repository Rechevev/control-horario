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
  fm_tecnico             VARCHAR(10) NULL,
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
--  Clientes: los laborales son un catálogo COMPARTIDO (creado_por solo
--  registra quién lo dio de alta). Los que tienen personal_de son de ese
--  usuario y nadie más los ve, ni a ellos ni a sus proyectos.
--  tipo_habitual: tipo que se propone al fichar (NULL = automático).
--  cuota_mensual: importe de la tarifa plana, solo informativo.
--  archivado: quitado de la lista (activo = 0), pero con trabajos hechos.
-- -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS clientes (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  nombre          VARCHAR(190) NOT NULL,
  nif             VARCHAR(20)  NULL,
  email           VARCHAR(190) NULL,
  telefono        VARCHAR(40)  NULL,
  notas           TEXT NULL,
  tipo_habitual   ENUM('facturable','garantia','tarifa_plana','bono') NULL,
  cuota_mensual   DECIMAL(10,2) NULL,
  fm_id           INT UNSIGNED NULL,
  fm_tarifa       TINYINT(1) NOT NULL DEFAULT 0,
  fm_bono_pedido  TINYINT(1) NOT NULL DEFAULT 0,
  personal_de     INT UNSIGNED NULL,
  activo          TINYINT(1) NOT NULL DEFAULT 1,
  archivado       TINYINT(1) NOT NULL DEFAULT 0,
  creado_por      INT UNSIGNED NULL,
  creado_en       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado_en  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_clientes_fm (fm_id),
  KEY idx_clientes_nif (nif),
  KEY idx_clientes_activo (activo),
  KEY idx_clientes_personal (personal_de, nombre),
  KEY idx_clientes_nombre (nombre),
  CONSTRAINT fk_clientes_personal FOREIGN KEY (personal_de)
    REFERENCES usuarios (id) ON DELETE RESTRICT ON UPDATE CASCADE,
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
--  personal = 1 => su cliente es personal (clientes.personal_de): solo lo ve
--  su dueño y no tiene nada que ver con FileMaker.
--  por_cerrar = 1 => espera a que su cliente esté en FileMaker.
--  exceso_aparte = 1 => las horas que no cupieron en el bono se
--  facturan aparte (si es 0, falta decidir qué hacer con ellas).
-- -------------------------------------------------------------
CREATE TABLE IF NOT EXISTS fichajes (
  id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  usuario_id      INT UNSIGNED NOT NULL,
  personal        TINYINT(1) NOT NULL DEFAULT 0,
  cliente_id      INT UNSIGNED NOT NULL,
  proyecto_id     INT UNSIGNED NULL,
  tipo            ENUM('facturable','garantia','tarifa_plana','bono') NOT NULL DEFAULT 'facturable',
  exceso_aparte   TINYINT(1) NOT NULL DEFAULT 0,
  con_parte       TINYINT(1) NULL,
  lugar           ENUM('remoto','taller','domicilio') NULL,
  salida          DECIMAL(10,2) NULL,
  por_cerrar      TINYINT(1) NOT NULL DEFAULT 0,
  motivo          VARCHAR(500) NULL,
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
  KEY idx_fichajes_tipo (tipo, inicio),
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
  fm_id            INT UNSIGNED NULL,
  fm_leido         DATETIME NULL,
  fm_albaran       VARCHAR(20) NULL,
  fm_completar     TINYINT(1) NOT NULL DEFAULT 0,
  creado_por       INT UNSIGNED NULL,
  creado_en        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bonos_codigo (codigo),
  UNIQUE KEY uq_bonos_fm (fm_id),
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
  anotado     TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  UNIQUE KEY uq_consumos (bono_id, fichaje_id),
  KEY idx_consumos_fichaje (fichaje_id),
  CONSTRAINT fk_consumos_bono FOREIGN KEY (bono_id)
    REFERENCES bonos (id) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_consumos_fichaje FOREIGN KEY (fichaje_id)
    REFERENCES fichajes (id) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -------------------------------------------------------------
--  Líneas que la app escribe en FileMaker. bono_id = 0: tarifa plana o,
--  si el fichaje es facturable o garantía, el parte creado.
--  fm_registro: recordId del bono, la tarifa o el parte. ultima_linea: la
--  última (o el último parte del cliente) que tenía antes de escribir; si se corta la conexión, permite
--  comprobar si la línea llegó y no repetirla.
--   pendiente: no está en FileMaker · enviando: no se sabe · hecha: está.
-- -------------------------------------------------------------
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

-- -------------------------------------------------------------
--  Administrador inicial
--  Email: admin@local.test   Contraseña: Admin1234!
--  Se obliga a cambiarla en el primer inicio de sesión.
-- -------------------------------------------------------------
INSERT INTO usuarios (nombre, email, password_hash, rol, debe_cambiar_password)
SELECT 'Administrador', 'admin@local.test',
       '$2y$10$IZRih/2bxUF9OEiX2ISRP.ZIdIWZPWkH23ZJ6TWbfWzr2H7xxQspe', 'admin', 1
WHERE NOT EXISTS (SELECT 1 FROM usuarios WHERE email = 'admin@local.test');

<?php
/**
 * Configuración general de la aplicación.
 * PLANTILLA: copia este archivo como config.php y ajusta los valores.
 * config.php NO se sube a git (está en .gitignore) porque contiene credenciales.
 */
declare(strict_types=1);

// --- Aplicación ------------------------------------------------------------
const APP_NAME  = 'Control horario';
const APP_ENV   = 'local';            // 'local' muestra errores; 'produccion' los oculta
const APP_TZ    = 'Europe/Madrid';
// Tarificación: mínimo, bloques y minutos de cortesía (35 min => 0,5 h; 36-65 => 1 h; 66-95 => 1,5 h…)
const TARIFA_MINIMO_MIN   = 30;
const TARIFA_BLOQUE_MIN   = 30;
const TARIFA_CORTESIA_MIN = 5;
const BONO_HORAS = 10;                  // horas de cada bono nuevo
const EMPRESA_NOMBRE = '';              // cabecera de los albaranes
const EMPRESA_DATOS  = '';              // p. ej. "CIF B00000000\nCalle, número\n01000 Ciudad"
const ICS_RECORDATORIO_HORA = '09:00';  // hora del aviso "Pendiente de facturar" en el .ics (día laborable siguiente)

// --- Base de datos (valores por defecto de XAMPP) ---------------------------
const DB_HOST    = '127.0.0.1';
const DB_PORT    = 3306;
const DB_NAME    = 'control_horario';
const DB_USER    = 'root';
const DB_PASS    = '';

// --- FileMaker (opcional, Data API) ------------------------------------------
const FM_SERVIDOR = '';               // p. ej. 'https://filemaker.miempresa.com'
const FM_IP       = '';               // opcional: IP interna, si el nombre no lleva a ella desde aquí
const FM_BASE     = '';               // nombre del archivo, sin .fmp12
const FM_USUARIO  = '';               // cuenta con el privilegio extendido fmrest
const FM_CLAVE    = '';
const FM_BONOS    = false;            // true: los bonos y tarifas planas se leen de FileMaker
const FM_SUFIJO   = '';               // '_pruebas': usa las copias bonos_pruebas, albaran_pruebas… (con una BD terminada en _pruebas)
const FM_ESCRIBIR = false;            // true: escribe en las copias (lo pone modo_pruebas.php)
const FM_ESCRIBIR_REAL = false;       // true: escribe en los archivos reales (lo pone escritura_real.php, que antes lo comprueba todo)

// --- Seguridad -------------------------------------------------------------
const SESSION_NAME        = 'control_horario_sid';
const SESSION_IDLE_MIN    = 120;      // cierre de sesión por inactividad (minutos)
const LOGIN_MAX_INTENTOS  = 5;        // intentos fallidos antes de bloquear
const LOGIN_BLOQUEO_MIN   = 15;       // minutos de bloqueo
const PASSWORD_MIN_LEN    = 8;

/**
 * Tablas con propietario (columna usuario_id).
 * Las funciones de includes/ownership.php SOLO aceptan tablas de esta lista,
 * así nunca se interpola en SQL un nombre de tabla que venga del usuario.
 * Al crear una tabla nueva en un proyecto, añádela aquí.
 */
const OWNED_TABLES = ['fichajes'];

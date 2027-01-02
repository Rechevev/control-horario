<?php
/**
 * Punto de entrada común. Cada página de /public empieza con:
 *   require __DIR__ . '/../includes/bootstrap.php';
 */
declare(strict_types=1);

if (!is_file(__DIR__ . '/../config/config.php')) {
    http_response_code(500);
    exit('Falta config/config.php. Copia config/config.example.php como config/config.php y ajusta los datos de conexión.' . PHP_EOL);
}
require __DIR__ . '/../config/config.php';

date_default_timezone_set(APP_TZ);
mb_internal_encoding('UTF-8');

if (APP_ENV === 'local') {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}

// --- Sesión segura -----------------------------------------------------------
session_name(SESSION_NAME);
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
ini_set('session.use_strict_mode', '1');
session_start();

// Caducidad por inactividad
if (isset($_SESSION['ultima_actividad']) && time() - $_SESSION['ultima_actividad'] > SESSION_IDLE_MIN * 60) {
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['flash'][] = ['warning', 'Tu sesión ha caducado por inactividad.'];
}
$_SESSION['ultima_actividad'] = time();

require __DIR__ . '/helpers.php';
require __DIR__ . '/db.php';
require __DIR__ . '/csrf.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/ownership.php';
require __DIR__ . '/horario.php';
require __DIR__ . '/filemaker.php';
require __DIR__ . '/filemaker_bonos.php';
require __DIR__ . '/filemaker_clientes.php';
require __DIR__ . '/filemaker_escritura.php';
require __DIR__ . '/bonos.php';
require __DIR__ . '/anydesk.php';

// Código actualizado sin haber ejecutado su migración: se dice qué falta
set_exception_handler(function (Throwable $ex): void {
    error_log((string) $ex);
    http_response_code(500);
    if ($ex instanceof PDOException && in_array($ex->getCode(), ['42S02', '42S22'], true)) {
        exit('Falta actualizar la base de datos: ejecuta el último archivo sql/migracion_00X (ver README).');
    }
    exit(APP_ENV === 'local' ? '<pre>' . e((string) $ex) . '</pre>' : 'Ha ocurrido un error. Vuelve a intentarlo.');
});

// --- CSRF: se valida en TODAS las peticiones POST, sin excepción --------------
if (isPost() && !verifyCsrf($_POST['_csrf'] ?? null)) {
    abort(419, 'El formulario ha caducado o no es válido. Vuelve a intentarlo.');
}

// --- Selector "Ver datos de" del administrador ------------------------------
handleOwnerSelector();

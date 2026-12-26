<?php
/**
 * Instala el vigilante de AnyDesk en el Mac: crea la tabla y lo deja arrancando
 * solo al iniciar sesión (LaunchAgent del usuario, sin sudo).
 *
 *   /Applications/XAMPP/xamppfiles/bin/php scripts/anydesk/instalar.php correo@dominio.com [http://localhost/control-horario/]
 *   /Applications/XAMPP/xamppfiles/bin/php scripts/anydesk/instalar.php --quitar
 *
 * Repetir la instalación es seguro y reinicia el vigilante (hazlo tras actualizar el código).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Solo desde la terminal.\n");
}
if (PHP_OS_FAMILY !== 'Darwin') {
    exit("Este instalador es para macOS.\n");
}
if (!is_file(__DIR__ . '/../../config/config.php')) {
    exit("Falta config/config.php.\n");
}
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/comun.php';
date_default_timezone_set(APP_TZ);

$uid = trim((string) shell_exec('id -u'));
if ($uid === '0') {
    exit("Ejecútalo con tu usuario, sin sudo.\n");
}
$plist = getenv('HOME') . '/Library/LaunchAgents/' . ETIQUETA_AGENTE . '.plist';
$arg = $argv[1] ?? '';

if ($arg === '--quitar') {
    ejecutar('launchctl', 'bootout', "gui/$uid/" . ETIQUETA_AGENTE);
    if (is_file($plist)) {
        unlink($plist);
    }
    exit("Vigilante quitado. Los fichajes y conexiones guardados no se tocan.\n");
}
if (!filter_var($arg, FILTER_VALIDATE_EMAIL)) {
    exit("Uso: php scripts/anydesk/instalar.php correo@dominio.com [URL de la app]\n     (el correo con el que entras en el control horario)\n");
}
$url = $argv[2] ?? URL_POR_DEFECTO;

$trace = buscarTrace();
if (!$trace) {
    exit("No encuentro el registro de AnyDesk (~/.anydesk/anydesk.trace). Abre AnyDesk una vez y repite.\n");
}
try {
    $pdo = conectarBD();
    $pdo->exec((string) file_get_contents(__DIR__ . '/../../sql/migracion_002_anydesk.sql'));
    $st = $pdo->prepare('SELECT id, nombre FROM usuarios WHERE email = :e AND activo = 1');
    $st->execute([':e' => mb_strtolower($arg)]);
    $usuario = $st->fetch();
} catch (PDOException $ex) {
    exit('Error con la base de datos (¿está MySQL arrancado en XAMPP?): ' . $ex->getMessage() . "\n");
}
if (!$usuario) {
    exit("No hay ningún usuario activo con el correo $arg en el control horario.\n");
}

$x = fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$args = [PHP_BINARY, realpath(__DIR__ . '/vigilar.php'), '--usuario=' . $usuario['id'], '--trace=' . $trace, '--url=' . $url];
$log = $x(carpetaDatos() . '/vigilante.log');
$xml = '<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>Label</key><string>' . ETIQUETA_AGENTE . '</string>
  <key>ProgramArguments</key><array>' . implode('', array_map(fn ($a) => "\n    <string>{$x($a)}</string>", $args)) . '
  </array>
  <key>RunAtLoad</key><true/>
  <key>KeepAlive</key><true/>
  <key>StandardOutPath</key><string>' . $log . '</string>
  <key>StandardErrorPath</key><string>' . $log . '</string>
</dict></plist>
';
if (!is_dir(dirname($plist))) {
    mkdir(dirname($plist), 0755, true);
}
file_put_contents($plist, $xml);

ejecutar('launchctl', 'bootout', "gui/$uid/" . ETIQUETA_AGENTE);
for ($i = 0, $codigo = 1; $i < 5 && $codigo !== 0; $i++) {      // bootout tarda un instante en soltarlo
    usleep(500000);
    $codigo = ejecutar('launchctl', 'bootstrap', "gui/$uid", $plist);
}
if ($codigo !== 0) {
    exit("No se pudo arrancar el vigilante (launchctl devolvió $codigo).\n");
}
notificar('Control horario', 'El vigilante de AnyDesk está en marcha.');
echo "Listo, {$usuario['nombre']}. El vigilante está en marcha.
  Registro de AnyDesk:  $trace
  App:                  $url
  Diario del vigilante: " . carpetaDatos() . "/vigilante.log
Conéctate a un equipo con AnyDesk para probarlo.\n";

<?php
declare(strict_types=1);

/** Funciones que comparten vigilar.php e instalar.php. */

const URL_POR_DEFECTO = 'http://localhost/control-horario/';
const ETIQUETA_AGENTE = 'local.control-horario.anydesk';

/** Registro de AnyDesk en macOS: sin instalar o instalado como servicio. Gana el más reciente. */
function buscarTrace(): ?string
{
    $rutas = array_filter([getenv('HOME') . '/.anydesk/anydesk.trace', '/var/log/anydesk.trace'], 'is_readable');
    usort($rutas, fn ($a, $b) => filemtime($b) <=> filemtime($a));
    return $rutas[0] ?? null;
}

function carpetaDatos(): string
{
    $dir = getenv('HOME') . '/Library/Application Support/ControlHorario';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    return $dir;
}

/** AnyDesk escribe en UTC; la app guarda la hora de APP_TZ. */
function horaLocal(string $utc): string
{
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone(APP_TZ))->format('Y-m-d H:i:s');
}

/** Como db(), pero lanza la excepción en vez de terminar el programa. */
function conectarBD(string $base = DB_NAME): PDO
{
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, $base), DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
    ]);
    $pdo->exec("SET time_zone = '" . date('P') . "'");
    return $pdo;
}

/** Ejecuta un programa sin pasar por la shell. Devuelve el código de salida. */
function ejecutar(string ...$cmd): int
{
    $p = @proc_open($cmd, [['file', '/dev/null', 'r'], STDOUT, ['file', '/dev/null', 'w']], $tubos);
    return is_resource($p) ? proc_close($p) : 127;
}

/** Reinicia el vigilante, si está instalado, para que lea la configuración actual. */
function reiniciarVigilante(): bool
{
    if (PHP_OS_FAMILY !== 'Darwin' || !is_file(getenv('HOME') . '/Library/LaunchAgents/' . ETIQUETA_AGENTE . '.plist')) {
        return false;
    }
    return ejecutar('launchctl', 'kickstart', '-k', 'gui/' . trim((string) shell_exec('id -u')) . '/' . ETIQUETA_AGENTE) === 0;
}

function abrirNavegador(string $url): void
{
    ejecutar('open', $url);
}

function notificar(string $titulo, string $texto): void
{
    ejecutar('osascript', '-e', 'on run argv', '-e', 'display notification (item 2 of argv) with title (item 1 of argv)', '-e', 'end run', $titulo, $texto);
}

function apuntar(string $texto): void
{
    echo date('Y-m-d H:i:s'), '  ', $texto, PHP_EOL;
}

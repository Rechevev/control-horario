<?php
/**
 * Vigila el registro de AnyDesk y, al empezar una conexión, la apunta en el
 * control horario y abre el navegador para elegir el cliente.
 * Lo arranca macOS al iniciar sesión (ver instalar.php). A mano:
 *
 *   php scripts/anydesk/vigilar.php --usuario=1 [--trace=RUTA] [--url=http://localhost/control-horario/]
 *   php scripts/anydesk/vigilar.php --simular [--trace=RUTA]    lista las conexiones del registro sin guardar nada
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Solo desde la terminal.\n");
}
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../includes/anydesk_registro.php';
require __DIR__ . '/comun.php';
date_default_timezone_set(APP_TZ);

/** Si te desconectas y vuelves al mismo equipo en este margen, sigue siendo la misma conexión. */
const RECONEXION_MIN = 5;

$op = getopt('', ['usuario:', 'trace:', 'url:', 'estado:', 'simular']);
$trace = $op['trace'] ?? buscarTrace();
if (!$trace) {
    exit("No encuentro el registro de AnyDesk. Indícalo con --trace=RUTA\n");
}

if (isset($op['simular'])) {
    $registro = new RegistroAnydesk();
    foreach ((new LectorRegistro($trace))->nuevas() as $linea) {
        foreach ($registro->linea($linea) as $ev) {
            printf("%s  %-6s  %s\n", horaLocal($ev['hora']), $ev['tipo'], $ev['direccion']);
        }
    }
    exit;
}

$usuario = (int) ($op['usuario'] ?? 0);
if ($usuario < 1) {
    exit("Falta --usuario=ID\n");
}
$url = rtrim($op['url'] ?? URL_POR_DEFECTO, '/') . '/';
$archivo = $op['estado'] ?? carpetaDatos() . '/estado.json';

$nuevo  = !is_file($archivo);
$estado = $nuevo ? [] : (json_decode((string) file_get_contents($archivo), true) ?: []);
$estado += ['lector' => [], 'registro' => [], 'cola' => [], 'filas' => []];

// Cada conexión recuerda en qué base de datos se apuntó: el modo de pruebas de FileMaker
// cambia de base y sus números no valen en la otra. Las anteriores a esto son de la real
$estado['filas'] = array_map(fn ($f) => is_array($f) ? $f : [preg_replace('/_pruebas$/', '', DB_NAME), (int) $f], $estado['filas']);

$lector   = new LectorRegistro($trace, $estado['lector']);
$registro = new RegistroAnydesk($estado['registro']);
if ($nuevo) {
    $lector->irAlFinal();
}
$guardar = function () use (&$estado, $archivo, $lector, $registro): void {
    $estado['lector']   = $lector->estado();
    $estado['registro'] = $registro->estado();
    file_put_contents("$archivo.tmp", json_encode($estado, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    rename("$archivo.tmp", $archivo);
};
$guardar();
apuntar("Vigilando $trace (usuario $usuario)");

$avisadoSinBD = false;
while (true) {
    $lineas = $lector->nuevas();
    foreach ($lineas as $linea) {
        array_push($estado['cola'], ...$registro->linea($linea));
    }
    if ($lineas) {
        $guardar();
    }
    if ($estado['cola']) {
        try {
            procesarCola($estado, $usuario, $url, $guardar);
            $avisadoSinBD = false;
        } catch (PDOException $ex) {
            // La cola queda guardada: se apuntará con su hora real en cuanto haya base de datos
            apuntar('Base de datos: ' . $ex->getMessage());
            if (!$avisadoSinBD) {
                notificar('AnyDesk conectado, pero no puedo fichar', 'Arranca MySQL y Apache en XAMPP. La hora de inicio ya está guardada.');
                $avisadoSinBD = true;
            }
            sleep(4);
        }
    }
    sleep(1);
}

/** Pasa la cola a la base de datos y avisa de lo que siga abierto. */
function procesarCola(array &$estado, int $usuario, string $url, callable $guardar): void
{
    $pdo = conectarBD();                 // conexión nueva cada vez: MySQL cierra las inactivas
    $abrir = [];
    while ($estado['cola']) {
        $ev = $estado['cola'][0];
        $hora = horaLocal($ev['hora']);
        if ($ev['tipo'] === 'inicio') {
            $fila = apuntarInicio($pdo, $usuario, $ev['direccion'], $hora);
            $estado['filas'][$ev['clave']] = [DB_NAME, $fila['id']];
            $abrir[$fila['id']] = $fila + ['direccion' => $ev['direccion']];
            apuntar("Inicio {$ev['direccion']} a las $hora (conexión {$fila['id']})");
        } elseif ($clave = $estado['filas'][$ev['clave']] ?? null) {
            [$base, $id] = $clave;
            unset($estado['filas'][$ev['clave']]);
            // Puede haber dos ventanas con el mismo equipo: termina al cerrar la última
            if (!in_array($clave, $estado['filas'], true)) {
                $suya = $base === DB_NAME ? $pdo : conectarBD($base);
                apuntarFin($suya, $id, $hora);
                if ($base === DB_NAME) {
                    unset($abrir[$id]);
                }
                apuntar("Fin {$ev['direccion']} a las $hora (conexión $id)");
                avisarFin($suya, $id);
            }
        }
        array_shift($estado['cola']);
        $guardar();
    }
    foreach ($abrir as $id => $fila) {
        if ($fila['fichaje_id'] === null) {
            abrirNavegador($url . 'temporizador.php?conexion=' . $id);
            notificar('Temporizador en marcha', 'Conexión con ' . $fila['direccion'] . '. Elige el cliente en el navegador.');
        } elseif ($fila['reabierto']) {
            abrirNavegador($url . 'temporizador.php?id=' . $fila['fichaje_id']);
            notificar('Reconexión con ' . $fila['direccion'], 'El temporizador que habías detenido vuelve a contar.');
        } else {
            notificar('Reconexión con ' . $fila['direccion'], 'Sigue contando en el mismo temporizador.');
        }
    }
}

/**
 * Crea la conexión o reabre la que se acaba de cortar. Repetirla no la duplica.
 * Si entretanto se detuvo su temporizador, vuelve a ponerlo en marcha: así una
 * reconexión no genera otro fichaje (ni otro mínimo). Uno ya facturado no se toca.
 */
function apuntarInicio(PDO $pdo, int $usuario, string $direccion, string $hora): array
{
    $st = $pdo->prepare(
        'SELECT x.id, x.fichaje_id, f.fin AS fichaje_fin
           FROM conexiones_anydesk x
      LEFT JOIN fichajes f ON f.id = x.fichaje_id
          WHERE x.usuario_id = :u AND x.direccion = :d AND x.descartada = 0 AND x.inicio <= :i
            AND (x.fin IS NULL OR x.fin >= :limite)
            AND (x.fichaje_id IS NULL OR f.fin IS NULL OR (f.fin >= :limite2 AND f.facturado = 0
                 AND NOT EXISTS (SELECT 1 FROM bono_consumos bc WHERE bc.fichaje_id = f.id AND bc.anotado = 1)
                 AND NOT EXISTS (SELECT 1 FROM fm_lineas l WHERE l.fichaje_id = f.id AND l.estado <> \'pendiente\')))
          ORDER BY x.inicio DESC LIMIT 1'
    );
    $limite = date('Y-m-d H:i:s', strtotime($hora) - RECONEXION_MIN * 60);
    $st->execute([':u' => $usuario, ':d' => $direccion, ':i' => $hora, ':limite' => $limite, ':limite2' => $limite]);
    if ($x = $st->fetch()) {
        $reabierto = $x['fichaje_fin'] !== null;
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE conexiones_anydesk SET fin = NULL WHERE id = :id')->execute([':id' => $x['id']]);
        if ($reabierto) {
            $pdo->prepare('UPDATE fichajes SET fin = NULL WHERE id = :id')->execute([':id' => $x['fichaje_id']]);
        }
        $pdo->commit();
        return ['id' => (int) $x['id'], 'fichaje_id' => $x['fichaje_id'], 'reabierto' => $reabierto];
    }
    $pdo->prepare(
        'INSERT INTO conexiones_anydesk (usuario_id, direccion, inicio) VALUES (:u, :d, :i)
         ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
    )->execute([':u' => $usuario, ':d' => $direccion, ':i' => $hora]);
    return ['id' => (int) $pdo->lastInsertId(), 'fichaje_id' => null, 'reabierto' => false];
}

function apuntarFin(PDO $pdo, int $id, string $hora): void
{
    $pdo->prepare('UPDATE conexiones_anydesk SET fin = GREATEST(inicio, :f) WHERE id = :id')->execute([':f' => $hora, ':id' => $id]);
}

function avisarFin(PDO $pdo, int $id): void
{
    $st = $pdo->prepare(
        'SELECT x.direccion, x.fichaje_id, x.descartada, f.fin AS fichaje_fin, c.nombre AS cliente
           FROM conexiones_anydesk x
      LEFT JOIN fichajes f ON f.id = x.fichaje_id
      LEFT JOIN clientes c ON c.id = f.cliente_id
          WHERE x.id = :id'
    );
    $st->execute([':id' => $id]);
    $x = $st->fetch();
    if (!$x || $x['descartada']) {
        return;
    }
    if ($x['fichaje_id'] === null) {
        notificar('Conexión terminada sin cliente', "Falta indicar el cliente de {$x['direccion']} en el temporizador.");
    } elseif ($x['fichaje_fin'] === null) {
        notificar('Conexión terminada', "El temporizador de {$x['cliente']} sigue en marcha.");
    }
}

<?php
/**
 * Pone la aplicación a trabajar con las copias de FileMaker (…_pruebas) y con una copia de
 * su base de datos MySQL, o la devuelve a la normalidad. No toca los datos reales.
 *
 *   php scripts/filemaker/modo_pruebas.php activar          (la copia de MySQL se hace la primera vez)
 *   php scripts/filemaker/modo_pruebas.php activar --nueva  (borra la copia de MySQL y la hace otra vez)
 *   php scripts/filemaker/modo_pruebas.php desactivar
 *
 * Los id de técnico de los usuarios se conservan al entrar y al salir, y el vigilante de AnyDesk
 * se reinicia para que apunte las conexiones donde mira la web.
 * La configuración real se guarda mientras tanto en config/config.real.php (no se sube a git).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Solo desde la terminal.\n");
}
$config = __DIR__ . '/../../config/config.php';
$real = __DIR__ . '/../../config/config.real.php';
$orden = $argv[1] ?? '';
if (!is_file($config) || !in_array($orden, ['activar', 'desactivar'], true)) {
    exit(is_file($config) ? "Uso: php scripts/filemaker/modo_pruebas.php activar | desactivar\n" : "Falta config/config.php.\n");
}

require $config;                                         // al desactivar, DB_NAME es la copia
require __DIR__ . '/../../includes/filemaker.php';
require __DIR__ . '/../anydesk/comun.php';

/** Copia los id de técnico que falten en los usuarios de $a. */
function copiarTecnicos(string $de, string $a): void
{
    $id = fn (string $n) => '`' . str_replace('`', '``', $n) . '`';
    conectarBD($a)->exec('UPDATE usuarios u JOIN ' . $id($de) . '.usuarios o ON o.id = u.id AND o.email = u.email
                             SET u.fm_tecnico = o.fm_tecnico WHERE u.fm_tecnico IS NULL AND o.fm_tecnico IS NOT NULL');
}

function avisarVigilante(): void
{
    echo reiniciarVigilante() ? "Vigilante de AnyDesk reiniciado.\n" : '';
}

if ($orden === 'desactivar') {
    if (!is_file($real)) {
        exit("El modo de pruebas no está activado.\n");
    }
    if (file_put_contents($config, file_get_contents($real)) === false) {
        exit("No se pudo escribir config/config.php. Tu configuración real está en config/config.real.php.\n");
    }
    unlink($real);
    try {
        copiarTecnicos(DB_NAME, preg_replace('/_pruebas$/', '', DB_NAME));
    } catch (PDOException $ex) {
        echo 'No se han podido conservar los id de técnico: ' . $ex->getMessage() . "\n";
    }
    avisarVigilante();
    exit("Modo de pruebas desactivado: la aplicación vuelve a tus datos reales y a tu configuración de antes.\n");
}
if (is_file($real)) {
    avisarVigilante();
    exit("El modo de pruebas ya estaba activado. Para empezar de cero, desactívalo antes.\n");
}

if (!FileMaker::configurado()) {
    exit("Faltan los datos de FileMaker en config/config.php.\n");
}
$pruebas = DB_NAME . '_pruebas';
try {
    // Primero, que la cuenta entre en todas las copias que usa la app
    foreach (['clientes' => 'ClienteLista', 'bonos' => 'BonosDeClientes', 'albaran' => 'Albaranes', 'tarifasplanas' => 'TarifasPlanas', 'partes' => 'Partes_AppleSAT', 'movim' => null, 'gtarifas' => null] as $archivo => $presentacion) {
        try {
            $fm = FileMaker::desdeConfig($archivo . '_pruebas');
            $presentacion ? $fm->total($presentacion) : $fm->presentaciones();
            $fm->cerrar();
        } catch (FileMakerError $ex) {
            exit("{$archivo}_pruebas: " . $ex->getMessage() . "\nNo se ha cambiado nada.\n");
        }
    }

    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', DB_HOST, DB_PORT), DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $id = fn (string $n) => '`' . str_replace('`', '``', $n) . '`';
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = :b');
    $st->execute([':b' => $pruebas]);
    $hay = (int) $st->fetchColumn() > 0;
    if (!$hay || ($argv[2] ?? '') === '--nueva') {
        $pdo->exec('DROP DATABASE IF EXISTS ' . $id($pruebas));
        $pdo->exec('CREATE DATABASE ' . $id($pruebas) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $st = $pdo->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = :b AND TABLE_TYPE = 'BASE TABLE'");
        $st->execute([':b' => DB_NAME]);
        $tablas = $st->fetchAll(PDO::FETCH_COLUMN);
        $pdo->exec('USE ' . $id($pruebas));
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $pdo->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
        foreach ($tablas as $t) {
            $pdo->exec($pdo->query('SHOW CREATE TABLE ' . $id(DB_NAME) . '.' . $id($t))->fetch(PDO::FETCH_NUM)[1]);
            $pdo->exec('INSERT INTO ' . $id($t) . ' SELECT * FROM ' . $id(DB_NAME) . '.' . $id($t));
        }
        echo "Copia de la base de datos creada: $pruebas (" . count($tablas) . " tablas).\n";
    } else {
        copiarTecnicos(DB_NAME, $pruebas);
        echo "Se usa la copia de la base de datos de la última vez: $pruebas.\n";
    }
} catch (PDOException $ex) {
    exit('Error con la base de datos (¿está MySQL arrancado en XAMPP?): ' . $ex->getMessage() . "\nLa configuración no se ha cambiado.\n");
}

// Cambia cada constante donde esté; si falta, la añade detrás de declare()
$txt = $original = (string) file_get_contents($config);
$nuevas = '';
foreach (['DB_NAME' => $pruebas, 'FM_BONOS' => true, 'FM_SUFIJO' => '_pruebas', 'FM_ESCRIBIR' => true] as $nombre => $valor) {
    $valor = var_export($valor, true);
    $txt = preg_replace_callback('/^([ \t]*const[ \t]+' . $nombre . '[ \t]*=[ \t]*)[^;\n]*;/m', fn ($m) => $m[1] . $valor . ';', $txt, 1, $n);
    $nuevas .= $n ? '' : "\nconst $nombre = $valor;";
}
if ($nuevas !== '') {
    $tras = preg_match('/declare\(strict_types\s*=\s*1\);/', $txt, $m) ? $m[0] : '<' . '?php';
    $txt = substr_replace($txt, $tras . $nuevas, strpos($txt, $tras), strlen($tras));
}
if (file_put_contents($real, $original) === false || !chmod($real, 0600) || file_put_contents($config, $txt) === false) {
    exit("No se pudo guardar la configuración. Comprueba los permisos de la carpeta config.\n");
}
exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require $argv[1]; exit(DB_NAME === $argv[2] && FM_SUFIJO === "_pruebas" && FM_BONOS === true && FM_ESCRIBIR === true ? 0 : 1);')
    . ' ' . escapeshellarg($config) . ' ' . escapeshellarg($pruebas) . ' 2>/dev/null', $salida, $codigo);
if ($codigo !== 0) {
    file_put_contents($config, $original);
    unlink($real);
    exit("No he sabido cambiar config/config.php y lo he dejado como estaba.\n");
}
avisarVigilante();
echo "Modo de pruebas activado. Al terminar: php scripts/filemaker/modo_pruebas.php desactivar\n";

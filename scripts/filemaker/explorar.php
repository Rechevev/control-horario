<?php
/**
 * Comprueba la conexión con FileMaker y enseña los nombres de archivos, presentaciones y campos.
 * Solo lee la estructura: no consulta ni modifica ningún registro.
 *
 *   php scripts/filemaker/explorar.php                       archivos del servidor y si la cuenta entra en ellos
 *   php scripts/filemaker/explorar.php "Bonos" "Albaranes"   presentaciones y campos de esos archivos
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Solo desde la terminal.\n");
}
if (!is_file(__DIR__ . '/../../config/config.php')) {
    exit("Falta config/config.php.\n");
}
require __DIR__ . '/../../config/config.php';
require __DIR__ . '/../../includes/filemaker.php';

if (!FileMaker::configurado()) {
    exit("Faltan FM_SERVIDOR, FM_BASE, FM_USUARIO y FM_CLAVE en config/config.php (ver README, apartado FileMaker).\n");
}

/** "  - Horas (número, cálculo)". Lo automático y lo obligatorio importa para crear registros. */
function lineaCampo(array $c): string
{
    $clase = ['calculation' => ', cálculo', 'summary' => ', sumario'][$c['type'] ?? ''] ?? '';
    $clase .= (!empty($c['autoEnter']) ? ', automático' : '') . (!empty($c['notEmpty']) ? ', obligatorio' : '');
    $tipo = ['text' => 'texto', 'number' => 'número', 'date' => 'fecha', 'time' => 'hora', 'timeStamp' => 'fecha y hora', 'container' => 'contenedor'];
    return "  - {$c['name']} (" . ($tipo[$c['result'] ?? ''] ?? $c['result'] ?? '?') . "$clase)\n";
}

/** Todas las presentaciones de un archivo con sus campos. */
function mostrarArchivo(FileMaker $fm): void
{
    foreach ($fm->presentaciones() as $p) {
        echo "\n--- $p\n";
        try {
            $d = $fm->campos($p);
        } catch (FileMakerError $ex) {
            echo '  ' . $ex->getMessage() . "\n";
            continue;
        }
        echo $d['campos'] ? implode('', array_map('lineaCampo', $d['campos'])) : "  (sin campos)\n";
        foreach ($d['portales'] as $nombre => $campos) {
            echo "  Portal «{$nombre}»:\n" . implode('', array_map(fn ($c) => '  ' . lineaCampo($c), $campos));
        }
    }
}

$elegidos = array_slice($argv, 1);
try {
    $archivos = $elegidos ?: FileMaker::desdeConfig()->archivos();
} catch (FileMakerError $ex) {
    exit($ex->getMessage() . "\n");
}
if (!$elegidos) {
    echo 'Conexión correcta. ' . count($archivos) . " archivos con la Data API disponible:\n";
}
foreach ($archivos as $archivo) {
    try {
        $fm = FileMaker::desdeConfig($archivo);
        if ($elegidos) {
            echo "\n=== $archivo ===\n";
            mostrarArchivo($fm);
        } else {
            echo "  $archivo: " . count($fm->presentaciones()) . " presentaciones\n";
        }
        $fm->cerrar();
    } catch (FileMakerError $ex) {      // un archivo sin acceso no impide ver los demás
        echo ($elegidos ? '  ' : "  $archivo: ") . $ex->getMessage() . "\n";
    }
}
if (!$elegidos) {
    echo "\nPara ver los campos: php scripts/filemaker/explorar.php \"Archivo 1\" \"Archivo 2\"\n";
}

<?php
/**
 * Comprueba la conexión con FileMaker y enseña los nombres de presentaciones y campos.
 * Solo lee la estructura: no consulta ni modifica ningún registro.
 *
 *   php scripts/filemaker/explorar.php                       presentaciones, y campos de las de bonos, albaranes y partes
 *   php scripts/filemaker/explorar.php "Bonos" "Albaranes"   campos de esas presentaciones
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

/** "  - Horas (número, cálculo)" */
function lineaCampo(array $c): string
{
    $clase = ['calculation' => ', cálculo', 'summary' => ', sumario'][$c['type'] ?? ''] ?? '';
    $tipo = ['text' => 'texto', 'number' => 'número', 'date' => 'fecha', 'time' => 'hora', 'timeStamp' => 'fecha y hora', 'container' => 'contenedor'];
    return "  - {$c['name']} (" . ($tipo[$c['result'] ?? ''] ?? $c['result'] ?? '?') . "$clase)\n";
}

try {
    $fm = FileMaker::desdeConfig();
    $elegidas = array_slice($argv, 1);
    if (!$elegidas) {
        $todas = $fm->presentaciones();
        echo 'Conexión correcta. ' . count($todas) . " presentaciones:\n";
        foreach ($todas as $p) {
            echo "  $p\n";
        }
        $elegidas = preg_grep('/bono|albar|parte|tarifa/iu', $todas);
    }
    foreach ($elegidas as $p) {
        echo "\n=== $p ===\n";
        try {
            $d = $fm->campos($p);
        } catch (FileMakerError $ex) {
            echo '  ' . $ex->getMessage() . "\n";
            continue;
        }
        echo implode('', array_map('lineaCampo', $d['campos']));
        foreach ($d['portales'] as $nombre => $campos) {
            echo "  Portal «{$nombre}»:\n" . implode('', array_map(fn ($c) => '  ' . lineaCampo($c), $campos));
        }
    }
    $fm->cerrar();
} catch (FileMakerError $ex) {
    exit($ex->getMessage() . "\n");
}

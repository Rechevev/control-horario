<?php
/**
 * Dice de dónde sale cada parte reciente de la copia: de qué intervención de la app, de
 * probar_parte.php o de ninguna de las dos (hecho a mano o repetido). Solo lee.
 * No enseña datos de clientes. Hay que lanzarlo con el modo de pruebas activado.
 *
 *   php scripts/filemaker/revisar_partes.php 1037100      (los partes posteriores a ese número)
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
require __DIR__ . '/../../includes/filemaker_escritura.php';
require __DIR__ . '/../anydesk/comun.php';

$desde = (string) ($argv[1] ?? '');
if (!ctype_digit($desde)) {
    exit("Uso: php scripts/filemaker/revisar_partes.php NÚMERO   (enseña los partes posteriores a ese)\n");
}
if (!fmPruebas() || !str_ends_with(DB_NAME, '_pruebas')) {
    exit("Activa antes el modo de pruebas: php scripts/filemaker/modo_pruebas.php activar\n");
}
try {
    $fm = FileMaker::desdeConfig('partes' . FM_SUFIJO);
    $partes = array_reverse($fm->buscar(FM_PARTES_PRESENTACION, ['_PK_IDParte' => ">$desde"], '_PK_IDParte'));
    $fm->cerrar();
    $enlaces = [];
    foreach (conectarBD()->query(
        "SELECT l.fm_registro, f.id, f.inicio, f.fin FROM fm_lineas l JOIN fichajes f ON f.id = l.fichaje_id
          WHERE l.bono_id = 0 AND l.fm_registro IS NOT NULL AND f.tipo IN ('facturable', 'garantia')"
    ) as $f) {
        $enlaces[(int) $f['fm_registro']][] = $f;
    }
} catch (FileMakerError $ex) {
    exit('partes' . FM_SUFIJO . ': ' . $ex->getMessage() . "\n");
} catch (PDOException $ex) {
    exit('Error con la base de datos: ' . $ex->getMessage() . "\n");
}

$n = ['app' => 0, 'prueba' => 0, 'otros' => 0];
foreach ($partes as $p) {
    $c = $p['fieldData'];
    $f = $enlaces[(int) $p['recordId']] ?? [];
    if ($f) {
        $n['app']++;
        $origen = 'app: ' . implode(' y ', array_map(fn ($x) => "intervención {$x['id']}, del " . date('d/m H:i', strtotime($x['inicio'])) . ' a ' . date('H:i', strtotime($x['fin'])), $f));
    } elseif (str_starts_with(mb_strtolower(trim((string) $c['TrabajoEfectuado'])), 'prueba de la aplicación: trabajo')) {
        $n['prueba']++;
        $origen = 'probar_parte.php';
    } else {
        $n['otros']++;
        $origen = 'OJO: sin intervención en la app';
    }
    printf("  %s  %s h  %-23s  garantía %-2s  %-4s  %s\n", $c['_PK_IDParte'], $c['Horas'] === '' ? '-' : $c['Horas'], mb_substr((string) $c['TipoAsistencia'], 0, 23),
        trim((string) $c['Garantia']) ?: '-', $c['idTecnico'], $origen);
}
echo "\nPartes posteriores al $desde: " . count($partes) . ". De la app: {$n['app']}. De probar_parte.php: {$n['prueba']}. Sin intervención: {$n['otros']}.\n";

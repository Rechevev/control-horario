<?php
/**
 * Compara cómo queda el técnico en las líneas de bono y de tarifa plana: las últimas de la copia
 * (donde escribe la app) y las del original (hechas a mano). Solo lee.
 * Enseña los id y nombres de técnico; no enseña clientes, descripciones ni firmas de clientes.
 *
 *   php scripts/filemaker/comprobar_tecnico.php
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
    exit("Faltan los datos de FileMaker en config/config.php.\n");
}

/** archivo => [presentación con portal, portal, presentación de la tabla de líneas, campo de la tarifa o el bono] */
const LINEAS = [
    'tarifasplanas' => ['TarifasPlanas', 'TarifaPlana_Lineas', 'Tabla Lineas', '_fKTarifaPlana'],
    'bonos'         => ['BonosDeClientes', 'bono_lineasBONO', 'LineaBono', 'numeroBono'],
];

foreach (LINEAS as $archivo => [$presentacion, $portal, $tabla, $numero]) {
    foreach (['_pruebas' => 'COPIA', '' => 'ORIGINAL'] as $sufijo => $que) {
        echo "\n=== $archivo$sufijo ($que) ===\n";
        try {
            $fm = FileMaker::desdeConfig($archivo . $sufijo);
            // Qué campo de técnico hay en pantalla y de qué lista salen los nombres
            $m = $fm->campos($presentacion);
            foreach ($m['portales'][$portal] ?? [] as $c) {
                if (!str_contains(mb_strtolower($c['name']), 'tecnico')) {
                    continue;
                }
                $lista = (string) ($c['valueList'] ?? '');
                echo "  En pantalla: {$c['name']} (" . ($c['displayType'] ?? '?') . ')' . ($lista === '' ? '' : ", lista «{$lista}»") . "\n";
                foreach ($m['listas'] as $l) {
                    if ($lista !== '' && ($l['name'] ?? '') === $lista) {
                        $v = array_map(fn ($x) => trim((string) ($x['value'] ?? '')) . (($x['displayValue'] ?? '') !== ($x['value'] ?? '') ? ' = ' . trim((string) $x['displayValue']) : ''), $l['values'] ?? []);
                        echo '    ' . ($v ? implode(' | ', array_slice($v, 0, 30)) : '(la lista está vacía)') . "\n";
                    }
                }
            }
            $total = $fm->total($tabla);
            $filas = iterator_to_array($fm->registros($tabla, null, max(1, $total - 299)), false);
            $parejas = [];
            foreach ($filas as $r) {
                $c = $r['fieldData'];
                $k = 'id_Tecnico ' . (trim((string) ($c['id_Tecnico'] ?? '')) ?: '(vacío)') . ', FirmaTecnico '
                    . (array_key_exists('FirmaTecnico', $c) ? (mb_substr(trim((string) $c['FirmaTecnico']), 0, 30) ?: '(vacío)') : '(no está)');
                $parejas[$k] = ($parejas[$k] ?? 0) + 1;
            }
            arsort($parejas);
            echo '  Últimas ' . count($filas) . " líneas:\n";
            foreach (array_slice($parejas, 0, 10, true) as $k => $n) {
                printf("  %5d  %s\n", $n, $k);
            }
            echo "  Las 5 más recientes:\n";
            foreach (array_slice($filas, -5) as $r) {
                $c = $r['fieldData'];
                printf("    n.º %s, %s, %s h: id_Tecnico %s, FirmaTecnico %s\n", $c[$numero] ?? '?', FileMaker::fecha($c['FechaTrabajo'] ?? '') ?? '-', $c['HoraTrabajo'] ?? '-',
                    trim((string) ($c['id_Tecnico'] ?? '')) ?: '(vacío)', mb_substr(trim((string) ($c['FirmaTecnico'] ?? '')), 0, 30) ?: '(vacío)');
            }
            $fm->cerrar();
        } catch (FileMakerError $ex) {
            echo '  ' . $ex->getMessage() . "\n";
        }
    }
}

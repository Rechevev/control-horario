<?php
/**
 * Mira cómo se rellenan los últimos partes en FileMaker, para crear desde la app uno igual.
 * Solo lee. Enseña cuántos llevan cada campo y los valores de los campos de categoría (tipo de
 * asistencia, garantía, técnico, precio por hora…). De los textos, clientes y equipos solo dice si
 * están rellenos: no enseña nombres, descripciones, series ni PIN.
 *
 *   php scripts/filemaker/comprobar_partes.php [cuántos, por defecto 300]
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

const PRESENTACION = 'Partes_AppleSAT';
const PORTAL = 'partes_DetallePARTES';
/** Campos cuyo valor se enseña: son opciones o cifras, no datos de nadie. */
const CON_VALOR = ['TipoAsistencia', 'Garantia', 'Contrato_Descuento_Garantia', 'isFacturado', 'idTecnico', 'Sede', 'Horas', 'PrecioXHora',
    'SalidaTaller', 'numeroSalidasTaller', 'Kilometros_Precio', 'IVA_Tipo', 'MarcaDeEquipo', 'formaDePago'];
/** De estos, solo si están rellenos. */
const SOLO_SI = ['_FK_IDCliente', 'NombreEmpresa', 'PersonaDeContacto', 'ModeloDeEquipo', 'N_SerieDeEquipo', 'fechaRecepcion', 'FechaAsignacion',
    'FechaPresupuesto', 'FechaAceptacionPresupuesto', 'FechaCierre', 'Diagnostico', 'TrabajoEfectuado', 'Observaciones', 'Texto_a_facturar',
    'Notas', 'Kilometros', 'ImporteHoras', 'ImporteTotalPiezas', 'ImporteTotal_ConIVA', 'NumeroDeGSX', '_FK_IDAlbaran', 'firmaFechaHoraRecepcion', 'firmaFechaHoraRecogida'];

$cuantos = max(1, min(2000, (int) ($argv[1] ?? 300)));
try {
    $fm = FileMaker::desdeConfig('partes');
    $total = $fm->total(PRESENTACION);
    $grupos = [];
    foreach ($fm->registros(PRESENTACION, PORTAL, max(1, $total - $cuantos + 1)) as $r) {
        $c = $r['fieldData'];
        $g = &$grupos[mb_substr(trim((string) ($c['TipoAsistencia'] ?? '')), 0, 40) ?: '(vacío)'];
        $g['n'] = ($g['n'] ?? 0) + 1;
        $g['piezas'] = ($g['piezas'] ?? 0) + (int) (($r['portalData'][PORTAL] ?? []) !== []);
        foreach ([...CON_VALOR, ...SOLO_SI] as $campo) {
            if (!array_key_exists($campo, $c)) {
                $g['faltan'][$campo] = true;
            } elseif (($v = trim((string) $c[$campo])) !== '') {
                $g['llenos'][$campo] = ($g['llenos'][$campo] ?? 0) + 1;
                if (in_array($campo, CON_VALOR, true)) {
                    $v = mb_substr(preg_replace('/\s+/u', ' ', $v), 0, 30);
                    $g['valores'][$campo][$v] = ($g['valores'][$campo][$v] ?? 0) + 1;
                }
            }
        }
        unset($g);
    }
    // Opciones de las listas desplegables, y cómo son los partes con salida
    $meta = $fm->campos(PRESENTACION);
    $listas = [];
    foreach ($meta['campos'] as $c) {
        if (in_array($c['name'] ?? '', ['TipoAsistencia', 'Sede'], true)) {
            foreach ($meta['listas'] as $l) {
                if (($c['valueList'] ?? '') !== '' && ($l['name'] ?? '') === $c['valueList']) {
                    $listas[$c['name']] = array_map(fn ($v) => mb_substr((string) ($v['value'] ?? ''), 0, 40), array_slice($l['values'] ?? [], 0, 20));
                }
            }
        }
    }
    $domicilio = $fm->buscar(PRESENTACION, ['TipoAsistencia' => '*domicilio*'], '_PK_IDParte');
    $salidas = $fm->buscar(PRESENTACION, ['numeroSalidasTaller' => '>0'], '_PK_IDParte');
    $guiones = $fm->guiones();
    $fm->cerrar();
} catch (FileMakerError $ex) {
    exit('partes: ' . $ex->getMessage() . "\n");
}

echo "PARTES: $total en total; se miran los últimos " . array_sum(array_column($grupos, 'n')) . ".\n";
uasort($grupos, fn ($a, $b) => $b['n'] <=> $a['n']);
foreach (array_slice($grupos, 0, 8, true) as $tipo => $g) {
    echo "\n=== TipoAsistencia: $tipo ({$g['n']} partes) ===\n";
    printf("  %4d %%  con líneas de piezas\n", round($g['piezas'] * 100 / $g['n']));
    foreach ([...CON_VALOR, ...SOLO_SI] as $campo) {
        if (isset($g['faltan'][$campo])) {
            echo "     -    $campo: no está en la presentación\n";
            continue;
        }
        printf('  %4d %%  %s', round(($g['llenos'][$campo] ?? 0) * 100 / $g['n']), $campo);
        $valores = $g['valores'][$campo] ?? [];
        arsort($valores);
        $muestra = [];
        foreach (array_slice($valores, 0, 6, true) as $v => $n) {
            $muestra[] = "$v ($n)";
        }
        echo $muestra ? ': ' . implode(', ', $muestra) . (count($valores) > 6 ? '…' : '') . "\n" : "\n";
    }
}
echo "\n=== OPCIONES ===\n";
foreach (['TipoAsistencia', 'Sede'] as $campo) {
    echo "  $campo: " . (empty($listas[$campo]) ? '(sin lista de valores visible)' : implode(' | ', $listas[$campo])) . "\n";
}
foreach (['CON «DOMICILIO» EN EL TIPO DE ASISTENCIA' => $domicilio, 'CON SALIDA (numeroSalidasTaller mayor que 0)' => $salidas] as $que => $lista) {
    echo "\n=== PARTES $que: los " . count($lista) . " más recientes, hasta 500 ===\n";
    foreach ($lista ? ['TipoAsistencia', 'numeroSalidasTaller', 'SalidaTaller', 'totalSalidaTaller', 'Sede'] : [] as $campo) {
        $valores = array_count_values(array_map(fn ($r) => mb_substr(preg_replace('/\s+/u', ' ', trim((string) ($r['fieldData'][$campo] ?? ''))), 0, 60), $lista));
        arsort($valores);
        $muestra = [];
        foreach (array_slice($valores, 0, 8, true) as $v => $n) {
            $muestra[] = ($v === '' ? '(vacío)' : $v) . " ($n)";
        }
        echo "  $campo: " . implode(', ', $muestra) . "\n";
    }
}
echo "\nGuiones del archivo partes:\n  " . implode("\n  ", $guiones ?: ['(ninguno visible)']) . "\n";

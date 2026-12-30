<?php
/**
 * Prueba de escritura en una COPIA de FileMaker: crea un bono, sus líneas, su albarán y una
 * línea de tarifa plana, y dice qué rellena FileMaker solo y qué tendrá que rellenar la app.
 * Solo escribe en archivos cuyo nombre termina en "_pruebas". De los originales solo cuenta
 * los registros, antes y después, para avisar si la copia sigue enlazada con ellos.
 *
 *   php scripts/filemaker/probar_escritura.php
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
defined('APP_TZ') && date_default_timezone_set(APP_TZ);

const SUFIJO = '_pruebas';
const GUION_ALBARAN = 'App_LineaAlbaran';
const TECNICO = 'E4';
const PRESENTACIONES = ['bonos' => 'BonosDeClientes', 'albaran' => 'Albaranes', 'tarifasplanas' => 'TarifasPlanas'];

function resultado(bool $bien, string $texto): bool
{
    echo ($bien ? '  BIEN  ' : '  OJO   ') . $texto . "\n";
    return $bien;
}

function valor(mixed $v): string
{
    return trim((string) $v) === '' ? '(vacío)' : trim((string) $v);
}

/** Registros que se ven en cada presentación de un archivo. Las que no tengan tabla se omiten. */
function contarPresentaciones(FileMaker $fm): array
{
    $n = [];
    foreach ($fm->presentaciones() as $p) {
        try {
            $n[$p] = $fm->total($p);
        } catch (FileMakerError) {
        }
    }
    return $n;
}

/** Registros de cada archivo original. Solo lectura. */
function contarOriginales(): array
{
    $n = [];
    foreach (PRESENTACIONES as $archivo => $p) {
        $fm = FileMaker::desdeConfig($archivo);
        $n[$archivo] = $fm->total($p);
        $fm->cerrar();
    }
    return $n;
}

/** Añade una línea y dice si el total se ha puesto al día solo. */
function anadirLinea(FileMaker $fm, string $presentacion, int $id, string $portal, string $total, float $horas, array $extra = []): void
{
    $antes = $fm->registro($presentacion, $id, $portal);
    $fm->editar($presentacion, $id, [], $portal, [
        "$portal::FechaTrabajo" => date('m/d/Y'),
        "$portal::HoraTrabajo"  => $horas,
        "$portal::Descripcion"  => 'Prueba de la aplicación',
        "$portal::id_Tecnico"   => TECNICO,
    ] + $extra);
    $r = $fm->registro($presentacion, $id, $portal);
    $lineas = $r['portalData'][$portal] ?? [];
    resultado(count($lineas) === count($antes['portalData'][$portal] ?? []) + 1, "Línea de $horas h creada");
    $guardado = array_filter($lineas, fn ($l) => valor($l["$portal::id_Tecnico"]) === TECNICO && FileMaker::numero($l["$portal::HoraTrabajo"]) === $horas);
    resultado((bool) $guardado, 'La línea guarda las horas y el técnico ' . TECNICO);
    $esperado = (FileMaker::numero($antes['fieldData'][$total]) ?? 0) + $horas;
    resultado(abs((FileMaker::numero($r['fieldData'][$total]) ?? 0) - $esperado) < 0.01,
        "$total debe ser $esperado y es " . valor($r['fieldData'][$total]));
}

$abiertos = [];
$abrir = function (string $archivo) use (&$abiertos): FileMaker {
    return $abiertos[] = FileMaker::desdeConfig($archivo . SUFIJO);
};
$codigo = 0;
$antes = null;
try {
    // Todas las copias tienen que abrirse antes de escribir nada. movim guarda las líneas
    // de los albaranes y gtarifas, los precios: sin ellas el albarán saldría incompleto
    foreach (['bonos', 'albaran', 'movim', 'gtarifas', 'tarifasplanas'] as $archivo) {
        try {
            $abrir($archivo)->presentaciones();
        } catch (FileMakerError $ex) {
            throw new FileMakerError($archivo . SUFIJO . ': ' . $ex->getMessage() . ' No se ha escrito nada.');
        }
    }
    $bonos = $abrir('bonos');
    $albaran = $abrir('albaran');
    $tarifas = $abrir('tarifasplanas');
    $bonos->total(PRESENTACIONES['bonos']);
    $albaran->total(PRESENTACIONES['albaran']);
    $tarifas->total(PRESENTACIONES['tarifasplanas']);
    $movim = $abrir('movim');
    $movimAntes = contarPresentaciones($movim);
    if (!$movimAntes) {
        throw new FileMakerError('movim' . SUFIJO . ': la cuenta entra, pero no puede ver sus registros. No se ha escrito nada.');
    }
    $antes = contarOriginales();

    echo "\n=== BONO NUEVO ===\n";
    $max = 0;
    $cliente = null;
    foreach ($bonos->registros(PRESENTACIONES['bonos']) as $r) {
        if ((int) $r['fieldData']['numeroBono'] > $max && (int) $r['fieldData']['id_Cliente'] > 0) {
            [$max, $cliente] = [(int) $r['fieldData']['numeroBono'], (int) $r['fieldData']['id_Cliente']];
        }
    }
    if ($cliente === null) {
        throw new FileMakerError('La copia de bonos no tiene ningún bono con cliente.');
    }
    $idBono = $bonos->crear(PRESENTACIONES['bonos'], ['id_Cliente' => $cliente, 'LimiteHorasBono' => 10]);
    $b = $bonos->registro(PRESENTACIONES['bonos'], $idBono)['fieldData'];
    $numero = (int) $b['numeroBono'];
    resultado($numero === $max + 1, "Número: el anterior era el $max y el nuevo es el " . valor($b['numeroBono']));
    resultado(valor($b['isEstadoBono']) === '1', 'isEstadoBono = ' . valor($b['isEstadoBono']));
    resultado(FileMaker::fecha($b['fechaCreacion']) === date('Y-m-d'), 'Fecha: ' . valor($b['fechaCreacion']));
    resultado(FileMaker::numero($b['LimiteHorasBono']) === 10.0, 'Límite: ' . valor($b['LimiteHorasBono']));
    resultado(valor($b['ImporteBono']) !== '(vacío)', 'Importe: ' . valor($b['ImporteBono']));

    echo "\n=== LÍNEAS DEL BONO ===\n";
    anadirLinea($bonos, PRESENTACIONES['bonos'], $idBono, 'bono_lineasBONO', 'horasTotales', 1.5);
    anadirLinea($bonos, PRESENTACIONES['bonos'], $idBono, 'bono_lineasBONO', 'horasTotales', 8.5);
    $b = $bonos->registro(PRESENTACIONES['bonos'], $idBono)['fieldData'];
    resultado(valor($b['isEstadoBono']) === '0', 'Con las 10 h gastadas, isEstadoBono = ' . valor($b['isEstadoBono']) . ' (0 = se cierra solo)');

    echo "\n=== ALBARÁN ===\n";
    $idAlb = $albaran->crear(PRESENTACIONES['albaran'], ['id_Cliente' => $cliente, 'LimiteHorasBono' => 10, 'id_Bono' => $numero], GUION_ALBARAN);
    $a = $albaran->registro(PRESENTACIONES['albaran'], $idAlb)['fieldData'];
    // La línea del albarán se guarda en otro archivo: tiene que aparecer en la copia
    $nuevas = array_filter(contarPresentaciones($movim), fn ($n, $p) => $n === ($movimAntes[$p] ?? $n) + 1, ARRAY_FILTER_USE_BOTH);
    if (!resultado((bool) $nuevas, $nuevas ? 'La línea del albarán está en movim' . SUFIJO : 'La línea del albarán NO aparece en movim' . SUFIJO . ': no repitas la prueba hasta saber dónde ha ido')) {
        $codigo = 1;
    }
    resultado((int) $a['id'] > 0, 'Número de albarán: ' . valor($a['id']));
    resultado(valor($a['NombreEmpresa']) !== '(vacío)', 'Datos del cliente: ' . (valor($a['NombreEmpresa']) === '(vacío)' ? 'vacíos' : 'rellenos'));
    resultado((FileMaker::numero($a['Importe_TOTAL']) ?? 0) > 0, 'Importe total: ' . valor($a['Importe_TOTAL']));
    resultado(valor($a['id_Tecnico']) !== '(vacío)', 'Técnico: ' . valor($a['id_Tecnico']));
    $bonos->editar(PRESENTACIONES['bonos'], $idBono, ['id_Albaran' => (string) $a['id']]);
    $b = $bonos->registro(PRESENTACIONES['bonos'], $idBono)['fieldData'];
    resultado(valor($b['id_Albaran']) === valor($a['id']), "El bono $numero apunta al albarán " . valor($b['id_Albaran']));

    echo "\n=== TARIFA PLANA ===\n";
    $t = $tarifas->buscar(PRESENTACIONES['tarifasplanas'], ['isEstadoTarifa' => '==1'])[0] ?? null;
    if (!resultado($t !== null, 'Tarifa abierta para la prueba: ' . ($t ? 'n.º ' . $t['fieldData']['__pKTarifaPlana'] : 'ninguna'))) {
        $codigo = 1;
    } else {
        anadirLinea($tarifas, PRESENTACIONES['tarifasplanas'], (int) $t['recordId'], 'TarifaPlana_Lineas', 'HorasTotales', 0.5,
            ['TarifaPlana_Lineas::TipoActuacion' => 'Software']);
    }
} catch (FileMakerError $ex) {
    resultado(false, $ex->getMessage());
    $codigo = 1;
}
try {
    if ($antes !== null) {
        echo "\n=== ORIGINALES ===\n";
        foreach (contarOriginales() as $archivo => $n) {
            resultado($n === $antes[$archivo], "$archivo: tenía {$antes[$archivo]} registros y tiene $n"
                . ($n === $antes[$archivo] ? '' : '. Si nadie lo estaba usando, la copia sigue enlazada con él: no repitas la prueba'));
        }
    }
    foreach ($abiertos as $fm) {
        $fm->cerrar();
    }
} catch (FileMakerError $ex) {
    resultado(false, $ex->getMessage());
    $codigo = 1;
}
exit($codigo);

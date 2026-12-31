<?php
/**
 * Prueba de escritura en una COPIA de FileMaker: crea un bono, sus líneas, su albarán y una
 * línea de tarifa plana con las mismas funciones que la app, y compara el importe de su albarán
 * con los que hace el botón.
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
require __DIR__ . '/../../includes/filemaker_escritura.php';     // las mismas funciones que usa la app

if (!FileMaker::configurado()) {
    exit("Faltan FM_SERVIDOR, FM_BASE, FM_USUARIO y FM_CLAVE en config/config.php (ver README, apartado FileMaker).\n");
}
defined('APP_TZ') && date_default_timezone_set(APP_TZ);

const SUFIJO = '_pruebas';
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

/** Añade una línea como lo hará la app y comprueba el total y el estado. */
function anadirLinea(FileMaker $fm, string $destino, int $id, float $horas): void
{
    ['presentacion' => $p, 'portal' => $portal, 'total' => $total] = FM_DESTINOS[$destino];
    $antes = $fm->registro($p, $id, $portal);
    $ultima = null;
    $datos = ['fecha' => date('Y-m-d'), 'horas' => $horas, 'tecnico' => TECNICO, 'descripcion' => 'Prueba de la aplicación', 'tipo' => 'Software'];
    fmEscribirLinea($fm, $destino, $id, $datos, null, function (int $u) use (&$ultima): void {
        $ultima = $u;
    });
    // Como si se hubiera cortado la conexión: al repetirla tiene que ver que ya está
    fmEscribirLinea($fm, $destino, $id, $datos, $ultima);
    $r = $fm->registro($p, $id, $portal);
    $n = count($r['portalData'][$portal] ?? []) - count($antes['portalData'][$portal] ?? []);
    resultado($n === 1, $n === 1 ? "Línea de $horas h creada, y no se duplica al reintentar" : "Línea de $horas h: se han creado $n");
    $suma = round(fmSumaLineas($r, $portal), 2);
    resultado(FileMaker::numero($r['fieldData'][$total]) === $suma, "$total debe ser $suma y es " . valor($r['fieldData'][$total]));
    if ($destino === 'bono') {
        $estado = $suma < FileMaker::numero($r['fieldData']['LimiteHorasBono']) ? '1' : '0';
        resultado(valor($r['fieldData']['isEstadoBono']) === $estado, "isEstadoBono debe ser $estado y es " . valor($r['fieldData']['isEstadoBono']));
    }
}

/** Campos de importes, producto y estado con su valor. Nunca datos del cliente. */
function importes(array $campos): string
{
    $txt = [];
    foreach ($campos as $k => $v) {
        $c = substr((string) strrchr("::$k", ':'), 1);
        if (is_scalar($v) && trim((string) $v) !== '' && preg_match('/importe|precio|iva|base|unidad|producto|descuento|total|tarifa|coste|pvp|tecnico|limite|isFacturado|^id$|id_Bono/i', $c)
            && !preg_match('/nombre|empresa|cliente|correo|telefono|direccion|nif|banco|iban/i', $c)) {
            $txt[] = "$c = " . mb_strimwidth(trim((string) $v), 0, 40, '…');
        }
    }
    return $txt ? implode(' | ', $txt) : '(sin importes)';
}

/** Un albarán y sus líneas, para comparar los del botón con los de la app. */
function ensenarAlbaran(FileMaker $albaran, string $que, int $registro, array $portales): void
{
    echo "\n  $que\n    Albarán: " . importes($albaran->registro('Albaranes', $registro)['fieldData']) . "\n";
    foreach ($portales as $portal) {
        foreach ($albaran->registro('Albaranes', $registro, $portal)['portalData'][$portal] ?? [] as $l) {
            echo "    Línea ($portal): " . importes($l) . "\n";
        }
    }
}

/** Solo lee: qué precio tiene el producto, qué guiones hay y en qué se diferencian los albaranes. */
function revisarImportes(FileMaker $bonos, FileMaker $albaran, FileMaker $movim, FileMaker $gtarifas, FileMaker $tarifas): void
{
    echo "\n=== DE DÓNDE SALE EL IMPORTE (solo lectura) ===\n";
    foreach (['bonos' => $bonos, 'albaran' => $albaran, 'movim' => $movim, 'tarifasplanas' => $tarifas] as $archivo => $fm) {
        try {
            $g = array_filter($fm->guiones(), fn ($n) => preg_match('/total|importe|c[aá]lcul|calcul|actualiz|iva|l[ií]nea|precio|suma|horas/iu', $n));
            echo "  Guiones de $archivo: " . ($g ? implode(' · ', $g) : '(ninguno que lo parezca)') . "\n";
        } catch (FileMakerError $ex) {
            echo "  Guiones de $archivo: " . $ex->getMessage() . "\n";
        }
    }
    foreach ($gtarifas->presentaciones() as $p) {
        try {
            foreach ($gtarifas->campos($p)['campos'] as $c) {
                if ($c['type'] !== 'normal' || $c['result'] !== 'text' || !preg_match('/id|prod|cod|ref|part/i', $c['name']) || str_contains($c['name'], '::')) {
                    continue;
                }
                foreach (FM_LIMITES as $h) {
                    foreach ($gtarifas->buscar($p, [$c['name'] => "==Bono$h"]) as $r) {
                        echo "  Producto Bono$h (gtarifas, $p, {$c['name']}): " . importes($r['fieldData']) . "\n";
                    }
                }
            }
        } catch (FileMakerError) {      // presentación sin tabla o campo sin búsqueda
        }
    }
    $portales = array_keys($albaran->campos('Albaranes')['portales']);
    echo '  Portales de Albaranes: ' . ($portales ? implode(', ', $portales) : 'ninguno') . "\n";
    foreach ($movim->presentaciones() as $p) {
        try {
            $n = $movim->total($p);
            foreach ($n ? $movim->registros($p, null, $n) : [] as $r) {
                echo "  Última línea de movim ($p): " . importes($r['fieldData']) . "\n";
            }
        } catch (FileMakerError) {
        }
    }
    // Los dos últimos bonos de cada límite que tengan albarán
    $lista = iterator_to_array($bonos->registros('BonosDeClientes'), false);
    usort($lista, fn ($a, $b) => (int) $b['fieldData']['numeroBono'] <=> (int) $a['fieldData']['numeroBono']);
    $vistos = [];
    foreach ($lista as $b) {
        $h = (int) FileMaker::numero($b['fieldData']['LimiteHorasBono']);
        if (!(int) $b['fieldData']['id_Albaran'] || ($vistos[$h] ?? 0) >= ($h === FM_HORAS_TARIFA ? 4 : 2)) {
            continue;
        }
        $a = $albaran->buscar('Albaranes', ['id' => '==' . (int) $b['fieldData']['id_Albaran']])[0] ?? null;
        if ($a) {
            $vistos[$h] = ($vistos[$h] ?? 0) + 1;
            ensenarAlbaran($albaran, "Bono {$b['fieldData']['numeroBono']} de $h h, ImporteBono = " . valor($b['fieldData']['ImporteBono']), (int) $a['recordId'], $portales);
        }
    }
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

    revisarImportes($bonos, $albaran, $movim, $abrir('gtarifas'), $tarifas);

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
    $idBono = fmCrearBono($bonos, $cliente, 10);
    $b = $bonos->registro(PRESENTACIONES['bonos'], $idBono)['fieldData'];
    $numero = (int) $b['numeroBono'];
    resultado($numero === $max + 1, "Número: el anterior era el $max y el nuevo es el " . valor($b['numeroBono']));
    resultado(valor($b['isEstadoBono']) === '1', 'isEstadoBono = ' . valor($b['isEstadoBono']));
    resultado(FileMaker::fecha($b['fechaCreacion']) === date('Y-m-d'), 'Fecha: ' . valor($b['fechaCreacion']));
    resultado(FileMaker::numero($b['LimiteHorasBono']) === 10.0, 'Límite: ' . valor($b['LimiteHorasBono']));
    resultado(valor($b['ImporteBono']) !== '(vacío)', 'Importe: ' . valor($b['ImporteBono']));

    echo "\n=== LÍNEAS DEL BONO ===\n";
    anadirLinea($bonos, 'bono', $idBono, 1.5);
    anadirLinea($bonos, 'bono', $idBono, 8.5);

    echo "\n=== ALBARÁN ===\n";
    $a = fmCrearAlbaran($bonos, $albaran, $idBono, TECNICO);
    $otra = fmCrearAlbaran($bonos, $albaran, $idBono, TECNICO);     // repetirlo no debe crear otro
    resultado($a['id'] === $otra['id'], 'No se duplica al reintentar');
    // La línea del albarán se guarda en otro archivo: tiene que aparecer en la copia
    $nuevas = array_filter(contarPresentaciones($movim), fn ($n, $p) => $n === ($movimAntes[$p] ?? $n) + 1, ARRAY_FILTER_USE_BOTH);
    if (!resultado((bool) $nuevas, $nuevas ? 'La línea del albarán está en movim' . SUFIJO : 'La línea del albarán NO aparece en movim' . SUFIJO . ': no repitas la prueba hasta saber dónde ha ido')) {
        $codigo = 1;
    }
    resultado((int) $a['id'] > 0, 'Número de albarán: ' . valor($a['id']));
    resultado(valor($a['NombreEmpresa']) !== '(vacío)', 'Datos del cliente: ' . (valor($a['NombreEmpresa']) === '(vacío)' ? 'vacíos' : 'rellenos'));
    resultado((FileMaker::numero($a['Importe_TOTAL']) ?? 0) > 0, 'Importe total: ' . valor($a['Importe_TOTAL']));
    if ((FileMaker::numero($a['Importe_TOTAL']) ?? 0) <= 0) {
        // ¿Basta con poner la base y el IVA? Solo en la copia, para saber de qué depende el total
        $idAlb = (int) $albaran->buscar(PRESENTACIONES['albaran'], ['id' => '==' . (int) $a['id']])[0]['recordId'];
        ensenarAlbaran($albaran, 'El albarán de la app, tal como queda', $idAlb, array_keys($albaran->campos(PRESENTACIONES['albaran'])['portales']));
        $base = FileMaker::numero($b['ImporteBono']) ?? 0;
        foreach (['Con la base' => ['baseImponible_IVA_21' => $base], 'Con el IVA' => ['IVA_Importe' => round($base * 0.21, 2)]] as $que => $campos) {
            try {
                $albaran->editar(PRESENTACIONES['albaran'], $idAlb, $campos);
                echo "  $que: " . importes($albaran->registro(PRESENTACIONES['albaran'], $idAlb)['fieldData']) . "\n";
            } catch (FileMakerError $ex) {
                echo "  $que: " . $ex->getMessage() . "\n";
            }
        }
    }
    resultado(valor($a['id_Tecnico']) !== '(vacío)', 'Técnico: ' . valor($a['id_Tecnico']));
    $b = $bonos->registro(PRESENTACIONES['bonos'], $idBono)['fieldData'];
    resultado(valor($b['id_Albaran']) === valor($a['id']), "El bono $numero apunta al albarán " . valor($b['id_Albaran']));

    echo "\n=== TARIFA PLANA ===\n";
    $t = $tarifas->buscar(PRESENTACIONES['tarifasplanas'], ['isEstadoTarifa' => '==1'])[0] ?? null;
    if (!resultado($t !== null, 'Tarifa abierta para la prueba: ' . ($t ? 'n.º ' . $t['fieldData']['__pKTarifaPlana'] : 'ninguna'))) {
        $codigo = 1;
    } else {
        anadirLinea($tarifas, 'tarifa', (int) $t['recordId'], 0.5);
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

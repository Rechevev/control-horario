<?php
/**
 * Comprueba con los datos reales cómo se llevan las horas en FileMaker, para no suponerlo.
 * Solo lee y solo enseña recuentos, números de bono o tarifa e id de técnico: ni nombres
 * de clientes, ni descripciones, ni importes.
 *
 *   php scripts/filemaker/comprobar.php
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

/** Número de FileMaker, que puede llegar como número, texto con coma o vacío (null). */
function numero(mixed $v): ?float
{
    $v = str_replace(',', '.', trim((string) $v));
    return is_numeric($v) ? round((float) $v, 2) : null;
}

/** La Data API da las fechas en MM/dd/yyyy. */
function dia(mixed $v): ?string
{
    $d = DateTime::createFromFormat('!m/d/Y', trim((string) $v));
    return $d ? $d->format('Y-m-d') : null;
}

function sumar(array &$cuenta, string $clave): void
{
    $cuenta[$clave] = ($cuenta[$clave] ?? 0) + 1;
}

function lista(string $titulo, array $cuenta, int $max = 20): void
{
    echo "$titulo\n";
    arsort($cuenta);
    foreach (array_slice($cuenta, 0, $max, true) as $k => $n) {
        printf("  %6d  %s\n", $n, $k);
    }
    if (count($cuenta) > $max) {
        echo '          … y ' . (count($cuenta) - $max) . " valores más\n";
    }
}

/** Recuento común a bonos y tarifas: total escrito frente a la suma de sus líneas, y técnicos. */
function comprobarLineas(array $r, string $portal, string $num, array &$x): void
{
    $lineas = $r['portalData'][$portal] ?? [];
    $suma = 0.0;
    foreach ($lineas as $l) {
        $h = numero($l["$portal::HoraTrabajo"] ?? '');
        $suma += $h ?? 0;
        sumar($x['fracciones'], $h === null ? 'sin horas' : (fmod($h * 2, 1.0) == 0 ? 'múltiplo de media hora' : 'otra fracción'));
        $t = trim((string) ($l["$portal::id_Tecnico"] ?? ''));
        $f = dia($l["$portal::FechaTrabajo"] ?? '') ?? '';
        $x['tecnicos'][$t]['n'] = ($x['tecnicos'][$t]['n'] ?? 0) + 1;
        $x['tecnicos'][$t]['ultima'] = max($x['tecnicos'][$t]['ultima'] ?? '', $f);
        sumar($x['firma'], trim((string) ($l["$portal::FirmaCliente"] ?? '')) === '' ? 'vacía' : 'rellena');
    }
    $total = numero($r['fieldData']['HorasTotales'] ?? $r['fieldData']['horasTotales'] ?? '') ?? 0.0;
    if (count($lineas) >= 1000) {
        sumar($x['cuadre'], 'demasiadas líneas para comprobarlo');
    } elseif (abs($total - $suma) < 0.01) {
        sumar($x['cuadre'], 'coincide con la suma de sus líneas');
    } else {
        sumar($x['cuadre'], 'NO coincide');
        $x['descuadres'][] = "n.º $num: total $total, líneas " . round($suma, 2);
    }
}

function mostrarLineas(array $x): void
{
    lista("\nHoras totales:", $x['cuadre']);
    foreach (array_slice(array_reverse($x['descuadres']), 0, 10) as $d) {      // los más recientes
        echo "          $d\n";
    }
    lista("\nHoras de cada línea:", $x['fracciones']);
    lista("\nFirma del cliente en las líneas:", $x['firma']);
    echo "\nTécnicos (id: líneas, última fecha):\n";
    uasort($x['tecnicos'], fn ($a, $b) => strcmp($b['ultima'], $a['ultima']));
    foreach (array_slice($x['tecnicos'], 0, 15, true) as $id => $t) {
        echo '  ' . ($id === '' ? '(vacío)' : $id) . ": {$t['n']}, " . ($t['ultima'] ?: 'sin fecha') . "\n";
    }
}

const VACIO = ['cuadre' => [], 'descuadres' => [], 'fracciones' => [], 'firma' => [], 'tecnicos' => []];

function comprobarBonos(FileMaker $fm): void
{
    $x = VACIO;
    $n = 0;
    $limites = $estados = $albaran = $abiertos = $numeros = [];
    $ultimo = null;
    foreach ($fm->registros('BonosDeClientes', 'bono_lineasBONO') as $r) {
        $n++;
        $c = $r['fieldData'];
        $num = trim((string) $c['numeroBono']);
        $limite = numero($c['LimiteHorasBono']);
        $saldo = ($limite ?? 0) - (numero($c['horasTotales']) ?? 0);
        $cliente = trim((string) $c['id_Cliente']);
        sumar($limites, $limite === null ? 'sin límite' : "$limite h");
        sumar($estados, 'isEstadoBono = ' . (trim((string) $c['isEstadoBono']) === '' ? '(vacío)' : trim((string) $c['isEstadoBono']))
            . ($saldo > 0 ? ', quedan horas' : ($saldo < 0 ? ', horas de más' : ', gastado')));
        sumar($albaran, trim((string) $c['id_Albaran']) === '' ? 'sin albarán' : 'con albarán');
        sumar($numeros, $num);
        if ($cliente === '') {
            sumar($estados, 'sin cliente');
        } elseif ($saldo > 0) {
            sumar($abiertos, $cliente);
        }
        if ($ultimo === null || (int) $r['recordId'] > $ultimo[0]) {
            $ultimo = [(int) $r['recordId'], $num];
        }
        comprobarLineas($r, 'bono_lineasBONO', $num, $x);
    }
    echo "\n=== BONOS: $n ===\n";
    if (!$n) {
        return;
    }
    lista("\nLímite de horas:", $limites);
    lista("\nEstado y saldo (límite - horasTotales):", $estados);
    lista("\nAlbarán:", $albaran);
    echo "\nNumeración: el último creado es el {$ultimo[1]}; el número más alto, el " . max(array_map('intval', array_keys($numeros)))
        . '; repetidos: ' . count(array_filter($numeros, fn ($v) => $v > 1)) . "\n";
    echo 'Clientes con horas en un bono: ' . count($abiertos) . '; con horas en más de uno: ' . count(array_filter($abiertos, fn ($v) => $v > 1)) . "\n";
    mostrarLineas($x);
}

function comprobarTarifas(FileMaker $fm): void
{
    $x = VACIO;
    $n = 0;
    $estados = $vigentes = $tipos = $actuaciones = [];
    $hoy = date('Y-m-d');
    foreach ($fm->registros('TarifasPlanas', 'TarifaPlana_Lineas') as $r) {
        $n++;
        $c = $r['fieldData'];
        [$ini, $fin] = [dia($c['FechaInicio']), dia($c['FechaFinalizacion'])];
        $vigente = $ini !== null && $ini <= $hoy && ($fin === null || $fin >= $hoy);
        sumar($estados, 'isEstadoTarifa = ' . (trim((string) $c['isEstadoTarifa']) === '' ? '(vacío)' : trim((string) $c['isEstadoTarifa']))
            . ($vigente ? ', vigente hoy' : ', fuera de fechas') . ($fin === null ? ' (sin fecha final)' : ''));
        $cliente = trim((string) $c['_fKCliente']);
        if ($vigente && $cliente !== '') {
            sumar($vigentes, $cliente);
        }
        sumar($tipos, mb_substr(trim((string) $c['Tipo']), 0, 40) ?: '(vacío)');
        foreach ($r['portalData']['TarifaPlana_Lineas'] ?? [] as $l) {
            sumar($actuaciones, mb_substr(trim((string) ($l['TarifaPlana_Lineas::TipoActuacion'] ?? '')), 0, 40) ?: '(vacío)');
        }
        comprobarLineas($r, 'TarifaPlana_Lineas', (string) $c['__pKTarifaPlana'], $x);
    }
    echo "\n=== TARIFAS PLANAS: $n ===\n";
    if (!$n) {
        return;
    }
    lista("\nEstado y fechas:", $estados);
    echo "\nClientes con tarifa vigente: " . count($vigentes) . '; con más de una a la vez: ' . count(array_filter($vigentes, fn ($v) => $v > 1)) . "\n";
    lista("\nTipo de tarifa:", $tipos);
    lista("\nTipo de actuación de las líneas:", $actuaciones);
    mostrarLineas($x);
}

foreach (['bonos' => 'comprobarBonos', 'tarifasplanas' => 'comprobarTarifas'] as $archivo => $fn) {
    try {
        $fm = FileMaker::desdeConfig($archivo);
        $fn($fm);
        $fm->cerrar();
    } catch (FileMakerError $ex) {
        echo "\n$archivo: " . $ex->getMessage() . "\n";
    }
}

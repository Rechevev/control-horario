<?php
/**
 * Prueba de partes en una COPIA de FileMaker: crea uno facturable, otro en garantía y otro a
 * domicilio con la misma función que usará la app, y los compara con el último parte de control remoto hecho a mano.
 * Solo escribe en partes_pruebas. Del original solo lee: cuenta los registros antes y después, y toma
 * de allí el parte hecho a mano.
 * No enseña datos de clientes: de los textos solo dice si están rellenos.
 *
 *   php scripts/filemaker/probar_parte.php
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

if (!FileMaker::configurado()) {
    exit("Faltan FM_SERVIDOR, FM_BASE, FM_USUARIO y FM_CLAVE en config/config.php (ver README, apartado FileMaker).\n");
}
defined('APP_TZ') && date_default_timezone_set(APP_TZ);

const TECNICO = 'E4';
const ASISTENCIA = FM_ASISTENCIA['remoto'];
/** Campos que se pueden enseñar: cifras y opciones. */
const A_LA_VISTA = ['_PK_IDParte', 'TipoAsistencia', 'Sede', 'idTecnico', 'Garantia', 'isFacturado', 'fechaRecepcion', 'FechaCierre', 'Horas', 'PrecioXHora',
    'ImporteHoras', 'SalidaTaller', 'numeroSalidasTaller', 'totalSalidaTaller', 'IVA_Tipo', 'IVA_Importe', 'ImporteTotal_SinIVA', 'ImporteTotal_ConIVA'];

function resultado(bool $bien, string $texto): void
{
    echo ($bien ? '  BIEN  ' : '  OJO   ') . $texto . "\n";
}

function valor(mixed $v): string
{
    return trim((string) $v) === '' ? '(vacío)' : trim((string) $v);
}

function contarOriginal(): int
{
    $fm = FileMaker::desdeConfig('partes');
    $n = $fm->total(FM_PARTES_PRESENTACION);
    $fm->cerrar();
    return $n;
}

$partes = null;
$antes = null;
$codigo = 0;
try {
    $partes = FileMaker::desdeConfig('partes_pruebas');
    $partes->total(FM_PARTES_PRESENTACION);              // si la copia no está, se para aquí
    $antes = contarOriginal();

    // El último de control remoto hecho a mano sirve de modelo y da el cliente de la prueba. Se lee del
    // original, donde no hay partes de pruebas anteriores
    $original = FileMaker::desdeConfig('partes');
    $modelo = null;
    foreach ($original->registros(FM_PARTES_PRESENTACION, null, max(1, $antes - 499)) as $r) {
        if (trim((string) $r['fieldData']['TipoAsistencia']) === ASISTENCIA && (int) $r['fieldData']['_FK_IDCliente'] > 0
            && (FileMaker::numero($r['fieldData']['ImporteTotal_ConIVA']) ?? 0) > 0) {
            $modelo = $r;
        }
    }
    $original->cerrar();
    if (!$modelo) {
        throw new FileMakerError('No hay ningún parte de control remoto cobrado entre los últimos 500. No se ha escrito nada.');
    }
    $ver = function (array $c): void {
        foreach (A_LA_VISTA as $k) {
            echo "    $k = " . (array_key_exists($k, $c) ? valor($c[$k]) : '(no está en la presentación)') . "\n";
        }
    };
    echo "=== PARTE HECHO A MANO (modelo) ===\n";
    $ver($modelo['fieldData']);

    foreach (['FACTURABLE' => [false, null], 'EN GARANTÍA' => [true, null], 'A DOMICILIO' => [false, 30.0]] as $que => [$garantia, $salida]) {
        echo "\n=== PARTE $que ===\n";
        $d = ['cliente' => (int) $modelo['fieldData']['_FK_IDCliente'], 'fecha' => date('Y-m-d'), 'cierre' => date('Y-m-d'), 'horas' => 1.5, 'tecnico' => TECNICO,
              'motivo' => 'Prueba de la aplicación: motivo', 'trabajo' => "Prueba de la aplicación: trabajo ($que)", 'asistencia' => $salida === null ? ASISTENCIA : FM_ASISTENCIA['domicilio'], 'sede' => 'SADAR',
              'garantia' => $garantia, 'precio' => null, 'salida' => $salida];
        $ultimo = null;
        $id = fmCrearParte($partes, $d, null, function (int $u) use (&$ultimo): void {
            $ultimo = $u;
        });
        $tras = $partes->total(FM_PARTES_PRESENTACION);
        // Como si se hubiera cortado la conexión: al repetirlo tiene que ver que ya está
        resultado(fmCrearParte($partes, $d, $ultimo) === $id && $partes->total(FM_PARTES_PRESENTACION) === $tras, 'No se duplica al reintentar');
        $r = $partes->registro(FM_PARTES_PRESENTACION, $id);
        $c = $r['fieldData'];
        if (!fmParteCuadra($r, $garantia)) {       // como en los albaranes, puede calcularse al volver a guardar
            $partes->editar(FM_PARTES_PRESENTACION, $id, ['Horas' => 1.5]);
            $r = $partes->registro(FM_PARTES_PRESENTACION, $id);
            $c = $r['fieldData'];
            echo "  (El importe no cuadraba al crearlo; se ha guardado otra vez.)\n";
            if ($salida !== null && !fmParteCuadra($r, $garantia)) {
                $partes->editar(FM_PARTES_PRESENTACION, $id, ['totalSalidaTaller' => $salida]);
                $r = $partes->registro(FM_PARTES_PRESENTACION, $id);
                $c = $r['fieldData'];
                echo "  (Seguía sin cuadrar; se ha escrito totalSalidaTaller.)\n";
            }
        }
        $ver($c);
        foreach (['Diagnostico' => 'motivo', 'TrabajoEfectuado' => 'trabajo'] as $campo => $clave) {      // textos de la prueba, no de nadie
            resultado(trim((string) $c[$campo]) === $d[$clave], "$campo: se ha enviado «{$d[$clave]}» y ha quedado «" . valor($c[$campo]) . '»');
        }
        resultado((int) $c['_PK_IDParte'] > 0, 'Número de parte: ' . valor($c['_PK_IDParte']));
        resultado(fmParteCuadra($r, $garantia), 'Importe total: ' . valor($c['ImporteTotal_ConIVA']) . ($garantia ? ' (debe ser 0)' : ' (debe ser 1,5 h por su precio' . ($salida === null ? '' : ' más 30 de la salida') . ', más IVA)'));
        $faltan = array_keys(array_filter($modelo['fieldData'], fn ($v, $k) => trim((string) $v) !== '' && trim((string) ($c[$k] ?? '')) === '', ARRAY_FILTER_USE_BOTH));
        echo '  Campos que el hecho a mano tiene y este no: ' . ($faltan ? implode(', ', $faltan) : 'ninguno') . "\n";
    }
} catch (FileMakerError $ex) {
    resultado(false, 'partes_pruebas: ' . $ex->getMessage());
    $codigo = 1;
}
try {
    if ($antes !== null) {
        $n = contarOriginal();
        echo "\n=== ORIGINAL ===\n";
        resultado($n === $antes, "partes: tenía $antes registros y tiene $n" . ($n === $antes ? '' : '. Si nadie lo estaba usando, la copia sigue enlazada con él: no repitas la prueba'));
    }
    $partes?->cerrar();
} catch (FileMakerError $ex) {
    resultado(false, $ex->getMessage());
    $codigo = 1;
}
exit($codigo);

<?php
declare(strict_types=1);

/**
 * Lectura de hojas de cálculo para la importación de clientes, sin librerías externas.
 *  - CSV / TXT: detecta separador (; , o tabulador) y codificación (UTF-8 o Windows-1252).
 *  - XLSX: lee la primera hoja con ZipArchive + SimpleXML (extensión zip de PHP).
 * Devuelve un array de filas (cada fila, array de celdas como texto).
 */

const IMPORT_MAX_FILAS = 5000;

function leerHojaCalculo(string $ruta, string $nombreOriginal): array
{
    $ext = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION));
    if ($ext === 'xlsx') {
        return leerXlsx($ruta);
    }
    if ($ext === 'xls') {
        throw new RuntimeException('El formato .xls antiguo no está soportado. En Excel usa «Guardar como» > Libro de Excel (.xlsx) o CSV UTF-8.');
    }
    if (!in_array($ext, ['csv', 'txt'], true)) {
        throw new RuntimeException('Sube un archivo .xlsx o .csv.');
    }
    return leerCsv($ruta);
}

function leerCsv(string $ruta): array
{
    $txt = (string) file_get_contents($ruta);
    $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt);           // BOM UTF-8
    if (!mb_check_encoding($txt, 'UTF-8')) {
        $txt = mb_convert_encoding($txt, 'UTF-8', 'Windows-1252');
    }
    $primera = strtok($txt, "\r\n") ?: '';
    $conteo = [';' => substr_count($primera, ';'), ',' => substr_count($primera, ','), "\t" => substr_count($primera, "\t")];
    arsort($conteo);
    $sep = (string) array_key_first($conteo);

    $fh = fopen('php://temp', 'w+');
    fwrite($fh, $txt);
    rewind($fh);
    $filas = [];
    while (($fila = fgetcsv($fh, 0, $sep, '"', '')) !== false) {
        if ($fila === [null]) {
            continue;                                             // línea vacía
        }
        $filas[] = array_map(fn ($v) => trim((string) $v), $fila);
        if (count($filas) > IMPORT_MAX_FILAS + 1) {
            throw new RuntimeException('El archivo tiene más de ' . IMPORT_MAX_FILAS . ' filas. Divídelo en varios.');
        }
    }
    fclose($fh);
    return $filas;
}

function leerXlsx(string $ruta): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('Tu PHP no tiene la extensión zip activada. Guarda el Excel como CSV UTF-8 y súbelo de nuevo.');
    }
    $zip = new ZipArchive();
    if ($zip->open($ruta) !== true) {
        throw new RuntimeException('No se ha podido abrir el archivo Excel.');
    }
    $xml = fn (string $nombre) => ($c = $zip->getFromName($nombre)) !== false
        ? simplexml_load_string($c, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT)
        : null;

    // Textos compartidos
    $textos = [];
    if ($ss = $xml('xl/sharedStrings.xml')) {
        foreach ($ss->si as $si) {
            $t = '';
            if (isset($si->t)) {
                $t = (string) $si->t;
            }
            foreach ($si->r as $r) {                              // texto con formato
                $t .= (string) $r->t;
            }
            $textos[] = $t;
        }
    }

    // Primera hoja según workbook.xml + relaciones
    $hoja = 'xl/worksheets/sheet1.xml';
    $wb = $xml('xl/workbook.xml');
    $rels = $xml('xl/_rels/workbook.xml.rels');
    if ($wb && $rels && isset($wb->sheets->sheet[0])) {
        $rid = (string) $wb->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        foreach ($rels->Relationship as $rel) {
            if ((string) $rel['Id'] === $rid) {
                $target = ltrim((string) $rel['Target'], '/');
                $hoja = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
            }
        }
    }
    $sheet = $xml($hoja);
    $zip->close();
    if (!$sheet) {
        throw new RuntimeException('No se ha encontrado ninguna hoja en el Excel.');
    }

    $filas = [];
    foreach ($sheet->sheetData->row as $row) {
        $fila = [];
        foreach ($row->c as $c) {
            $ref = (string) $c['r'];
            $col = colIndex(preg_replace('/\d+/', '', $ref));
            $tipo = (string) $c['t'];
            $v = match ($tipo) {
                's'         => $textos[(int) $c->v] ?? '',
                'inlineStr' => (string) $c->is->t,
                'b'         => ((string) $c->v) === '1' ? 'VERDADERO' : 'FALSO',
                default     => (string) $c->v,
            };
            $fila[$col] = trim($v);
        }
        if ($fila && implode('', $fila) !== '') {
            $max = max(array_keys($fila));
            $filas[] = array_replace(array_fill(0, $max + 1, ''), $fila);
        }
        if (count($filas) > IMPORT_MAX_FILAS + 1) {
            throw new RuntimeException('El archivo tiene más de ' . IMPORT_MAX_FILAS . ' filas. Divídelo en varios.');
        }
    }
    return $filas;
}

/** "A" => 0, "B" => 1, "AA" => 26 */
function colIndex(string $letras): int
{
    $n = 0;
    foreach (str_split(strtoupper($letras)) as $l) {
        $n = $n * 26 + (ord($l) - 64);
    }
    return max(0, $n - 1);
}

/** Normaliza un encabezado: minúsculas, sin tildes ni símbolos. */
function normalizarEncabezado(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    return preg_replace('/[^a-z0-9]+/', ' ', $s);
}

/** Campos que se pueden importar y los encabezados que se reconocen para cada uno. */
const IMPORT_CAMPOS = [
    'nombre'   => ['label' => 'Nombre', 'alias' => ['nombre', 'cliente', 'razon social', 'empresa', 'nombre cliente', 'nombre fiscal', 'denominacion', 'name']],
    'nif'      => ['label' => 'NIF / CIF', 'alias' => ['nif', 'cif', 'dni', 'nif cif', 'cif nif', 'vat', 'nif iva']],
    'email'    => ['label' => 'Email', 'alias' => ['email', 'e mail', 'correo', 'correo electronico', 'mail']],
    'telefono' => ['label' => 'Teléfono', 'alias' => ['telefono', 'tel', 'tlf', 'movil', 'phone', 'telefono 1']],
    'notas'    => ['label' => 'Notas', 'alias' => ['notas', 'observaciones', 'comentarios', 'direccion', 'nota']],
];

/** Propone qué columna corresponde a cada campo a partir de la fila de encabezados. */
function detectarColumnas(array $encabezados): array
{
    $mapa = array_fill_keys(array_keys(IMPORT_CAMPOS), null);
    foreach ($encabezados as $i => $h) {
        $h = trim(normalizarEncabezado((string) $h));
        foreach (IMPORT_CAMPOS as $campo => $def) {
            if ($mapa[$campo] === null && in_array($h, $def['alias'], true)) {
                $mapa[$campo] = $i;
                continue 2;
            }
        }
    }
    return $mapa;
}

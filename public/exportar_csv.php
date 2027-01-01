<?php
/**
 * Exporta a CSV los fichajes del listado con los mismos filtros.
 * Formato pensado para Excel en español: separador ";", decimales con coma y BOM UTF-8.
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

[$where, $params, $flt] = filtrosFichajes();
$seg = sqlSegundos('f');

$filas = query(
    "SELECT f.id, f.inicio, f.fin, f.motivo, f.descripcion, f.coste_hora, f.facturado, f.facturado_en, f.tipo, " . sqlMinutosBono('f') . " AS min_bono,
            c.nombre AS cliente, c.nif, p.nombre AS proyecto, u.nombre AS usuario, $seg AS segundos
     " . SQL_FICHAJES_FROM . " WHERE $where ORDER BY f.inicio",
    $params
)->fetchAll();

$nombre = 'fichajes_' . ($flt['desde'] ?? 'inicio') . '_' . ($flt['hasta'] ?? date('Y-m-d')) . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $nombre . '"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // BOM para que Excel detecte UTF-8
$fila = fn (array $c) => fputcsv($out, $c, ';', '"', '');
$fila(['ID', 'Usuario', 'Cliente', 'NIF', 'Proyecto', 'Fecha', 'Inicio', 'Fin', 'Horas reales', 'Duración', 'Horas facturables', 'Coste/hora', 'Importe', 'Facturado', 'Fecha factura', 'Trabajo efectuado', 'Tipo', 'Horas de bono', 'Horas a facturar', 'Bonos', 'Motivo']);
foreach ($filas as $r) {
    $importe = importeAFacturar($r);
    $fila([
        $r['id'], $r['usuario'], $r['cliente'], $r['nif'], $r['proyecto'],
        fecha($r['inicio'], 'd/m/Y'), fecha($r['inicio'], 'H:i'), $r['fin'] ? fecha($r['fin'], 'H:i') : 'en marcha',
        horasDecimal($r['segundos']), hms((int) $r['segundos']), horasDecimal(segundosFacturables($r['segundos'])),
        $r['coste_hora'] !== null ? number_format((float) $r['coste_hora'], 2, ',', '') : '',
        $importe !== null ? number_format($importe, 2, ',', '') : '',
        segundosAFacturar($r) === 0 ? 'No procede' : ($r['facturado'] ? 'Sí' : 'No'), $r['facturado_en'] ? fecha($r['facturado_en'], 'd/m/Y') : '',
        $r['descripcion'],
        TIPOS_FICHAJE[$r['tipo']], horasDecimal($r['min_bono'] * 60), horasDecimal(segundosAFacturar($r)),
        $r['min_bono'] > 0 ? implode(' + ', array_column(consumosDeFichaje((int) $r['id']), 'codigo')) : '',
        $r['motivo'],
    ]);
}
fclose($out);

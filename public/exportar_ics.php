<?php
/**
 * Exporta el trabajo de un día a un archivo .ics (iCalendar, RFC 5545) para importarlo en Outlook.
 *   exportar_ics.php?fecha=2026-12-05
 * Un evento por fichaje terminado. El UID es fijo por fichaje, así que al volver a
 * importar el mismo día Outlook puede actualizar los eventos en lugar de duplicarlos.
 *
 * Fichajes SIN facturar: además se crea un evento-recordatorio "Pendiente de facturar"
 * el siguiente día laborable a la hora ICS_RECORDATORIO_HORA, con aviso (VALARM).
 * Outlook ignora las tareas (VTODO) al importar un .ics y solo acepta avisos relativos
 * al inicio de un evento, por eso el recordatorio es un evento corto con aviso al empezar.
 *   exportar_ics.php?fecha=2026-12-05&ambito=personal   => laboral (por defecto), personal o todos
 *   exportar_ics.php?fecha=2026-12-05&recordatorios=0   => sin recordatorios
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

$dia = fechaParam('fecha', date('Y-m-d'));
[$where, $params] = ownerScope('f');
$ambito = $_GET['ambito'] ?? 'laboral';
$where .= $ambito === 'todos' ? '' : ' AND f.personal = ' . (int) ($ambito === 'personal');
$params += [':d1' => $dia, ':d2' => date('Y-m-d', strtotime("$dia +1 day"))];

$filas = query(
    'SELECT f.id, f.inicio, f.fin, f.motivo, f.descripcion, f.coste_hora, f.facturado, f.actualizado_en, f.tipo, f.personal, ' . sqlMinutosBono('f') . ' AS min_bono,
            c.nombre AS cliente, p.nombre AS proyecto, u.nombre AS usuario
     ' . SQL_FICHAJES_FROM . "
      WHERE $where AND f.fin IS NOT NULL AND f.inicio >= :d1 AND f.inicio < :d2
      ORDER BY f.inicio",
    $params
)->fetchAll();

$conUsuario = isAdmin() && viewingUserId() === null;   // admin viendo a todos: se indica quién
$conRecordatorios = ($_GET['recordatorios'] ?? '1') !== '0';

// Hora del recordatorio de facturación (se puede definir en config.php)
if (!defined('ICS_RECORDATORIO_HORA')) {
    define('ICS_RECORDATORIO_HORA', '09:00');
}

/**
 * Momento del recordatorio: el siguiente día laborable (lun-vie) DESPUÉS del día exportado,
 * a la hora ICS_RECORDATORIO_HORA. Si ese momento ya ha pasado (se exporta un día antiguo),
 * el siguiente día laborable a esa hora que aún no haya pasado (hoy incluido).
 */
function inicioRecordatorio(string $dia): string
{
    $siguienteLaborable = function (DateTime $d): DateTime {
        do {
            $d->modify('+1 day');
        } while ((int) $d->format('N') >= 6);
        return $d;
    };
    $d = $siguienteLaborable(new DateTime($dia . ' ' . ICS_RECORDATORIO_HORA));
    $ahora = new DateTime();
    if ($d <= $ahora) {
        $d = new DateTime(date('Y-m-d') . ' ' . ICS_RECORDATORIO_HORA);
        if ($d <= $ahora || (int) $d->format('N') >= 6) {
            $d = $siguienteLaborable($d);
        }
    }
    return $d->format('Y-m-d H:i:s');
}

/** URL absoluta a una página de la app (para enlazar el fichaje desde Outlook). */
function urlApp(string $pagina): string
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/' . $pagina;
}

/** Escapa texto según RFC 5545 (\ ; , y saltos de línea). */
function icsTexto(string $s): string
{
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\n'], $s);
}

/** Pliega líneas a 75 octetos sin partir caracteres UTF-8. */
function icsLinea(string $linea): string
{
    $out = '';
    $actual = '';
    foreach (mb_str_split($linea) as $ch) {
        $limite = $out === '' ? 75 : 74;            // las de continuación empiezan con un espacio
        if (strlen($actual) + strlen($ch) > $limite) {
            $out .= ($out === '' ? '' : ' ') . $actual . "\r\n";
            $actual = '';
        }
        $actual .= $ch;
    }
    return $out . ($out === '' ? '' : ' ') . $actual . "\r\n";
}

/** DATETIME local => UTC en formato iCalendar (20261205T083000Z). */
function icsFecha(string $dt): string
{
    return (new DateTime($dt, new DateTimeZone(APP_TZ)))->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
}

$host = preg_replace('/[^a-z0-9.\-]/i', '', explode(':', $_SERVER['HTTP_HOST'] ?? 'localhost')[0]) ?: 'localhost';
$lineas = [
    'BEGIN:VCALENDAR',
    'VERSION:2.0',
    'PRODID:-//' . APP_NAME . '//Control horario//ES',
    'CALSCALE:GREGORIAN',
    'METHOD:PUBLISH',
    'X-WR-CALNAME:' . icsTexto(APP_NAME . ' ' . fecha($dia, 'd/m/Y')),
];
foreach ($filas as $r) {
    $seg = strtotime($r['fin']) - strtotime($r['inicio']);
    $titulo = etiquetaFichaje($r) . ($conUsuario ? ' (' . $r['usuario'] . ')' : '');
    $r['segundos'] = $seg;
    $aFacturar = segundosAFacturar($r);
    $importe = importeAFacturar($r);
    $desc = trim(($r['motivo'] ? "Motivo: {$r['motivo']}\n\n" : '') . ($r['descripcion'] ?? '') . "\n\n"
        . 'Duración: ' . duracion($seg) . ' · se contabilizan ' . horasMin(segundosFacturables($seg) / 60)
        . "\nTipo: " . ($r['personal'] ? 'Personal' : TIPOS_FICHAJE[$r['tipo']])
        . ($r['min_bono'] > 0 ? ' (' . horasMin($r['min_bono']) . ' de bono)' : '')
        . ($importe !== null ? "\nImporte: " . dinero($importe) : '')
        . ($aFacturar > 0 ? "\nFacturado: " . ($r['facturado'] ? 'sí' : 'no') : ''));
    array_push(
        $lineas,
        'BEGIN:VEVENT',
        'UID:fichaje-' . (int) $r['id'] . '@' . $host,
        'DTSTAMP:' . icsFecha(ahora()),
        'LAST-MODIFIED:' . icsFecha($r['actualizado_en']),
        'SEQUENCE:' . max(0, strtotime($r['actualizado_en']) - strtotime('2026-01-01')),
        'DTSTART:' . icsFecha($r['inicio']),
        'DTEND:' . icsFecha($r['fin']),
        'SUMMARY:' . icsTexto($titulo),
        'DESCRIPTION:' . icsTexto($desc),
        'CATEGORIES:' . icsTexto($r['cliente']),
        'TRANSP:OPAQUE',
        'END:VEVENT'
    );

    // Recordatorio de facturación para los fichajes pendientes
    if ($conRecordatorios && !$r['personal'] && !$r['facturado'] && $aFacturar > 0) {
        $ini = inicioRecordatorio($dia);
        $fin = date('Y-m-d H:i:s', strtotime("$ini +15 minutes"));
        $descRec = 'Pendiente de facturar el trabajo del ' . fecha($r['inicio'], 'd/m/Y H:i') . '–' . fecha($r['fin'], 'H:i') . ":\n"
            . etiquetaFichaje($r) . ' · ' . duracion($seg) . ' (a facturar ' . horasMin($aFacturar / 60) . ')'
            . ($importe !== null ? ' · ' . dinero($importe) : '')
            . ($r['descripcion'] ? "\n\n" . $r['descripcion'] : '')
            . "\n\nMarcar como facturado: " . urlApp('fichaje_form.php?id=' . (int) $r['id']);
        array_push(
            $lineas,
            'BEGIN:VEVENT',
            'UID:fichaje-' . (int) $r['id'] . '-facturar@' . $host,
            'DTSTAMP:' . icsFecha(ahora()),
            'SEQUENCE:' . max(0, strtotime($r['actualizado_en']) - strtotime('2026-01-01')),
            'DTSTART:' . icsFecha($ini),
            'DTEND:' . icsFecha($fin),
            'SUMMARY:' . icsTexto('💶 Pendiente de facturar: ' . $titulo),
            'DESCRIPTION:' . icsTexto($descRec),
            'CATEGORIES:' . icsTexto('Pendiente de facturar'),
            'TRANSP:TRANSPARENT',              // no ocupa la agenda como "ocupado"
            'BEGIN:VALARM',
            'ACTION:DISPLAY',
            'DESCRIPTION:' . icsTexto('Pendiente de facturar: ' . $titulo),
            'TRIGGER:-PT0M',                   // aviso al empezar el recordatorio
            'END:VALARM',
            'END:VEVENT'
        );
    }
}
$lineas[] = 'END:VCALENDAR';

if (!$filas && !isset($_GET['vacio'])) {
    flash('warning', 'No hay fichajes terminados el ' . fecha($dia, 'd/m/Y') . ' para exportar.');
    redirect(($_SERVER['HTTP_REFERER'] ?? '') !== '' && str_contains($_SERVER['HTTP_REFERER'], 'fichajes.php') ? 'fichajes.php' : 'temporizador.php');
}

header('Content-Type: text/calendar; charset=utf-8');
header('Content-Disposition: attachment; filename="trabajo_' . $dia . '.ics"');
header('Cache-Control: no-store');
echo implode('', array_map('icsLinea', $lineas));

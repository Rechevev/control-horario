<?php
declare(strict_types=1);

/**
 * =============================================================================
 *  CONTROL HORARIO · funciones del dominio
 * =============================================================================
 *  - clientes y proyectos: catálogo COMPARTIDO (todos los ven, cualquiera puede
 *    crear desde el temporizador; editar/borrar/importar solo el admin).
 *  - fichajes: tienen propietario (usuario_id) y pasan por ownership.php.
 *  - La única cifra común entre usuarios es el total de horas de un proyecto.
 * =============================================================================
 */

if (!in_array('fichajes', OWNED_TABLES, true)) {
    http_response_code(500);
    exit("Falta añadir 'fichajes' a OWNED_TABLES en config/config.php, por ejemplo: const OWNED_TABLES = ['fichajes'];" . PHP_EOL);
}

/** Fecha/hora actual en formato DATETIME, con la zona horaria de la app. */
function ahora(): string
{
    return date('Y-m-d H:i:s');
}

/**
 * Expresión SQL de la duración en segundos de un fichaje (activo = hasta ahora).
 * "Ahora" se toma de PHP (misma zona horaria que inicio/fin) y va como literal
 * entrecomillado con PDO::quote: con consultas preparadas reales un mismo
 * marcador no puede repetirse y esta expresión aparece varias veces por consulta.
 */
function sqlSegundos(string $alias = 'f'): string
{
    return "TIMESTAMPDIFF(SECOND, $alias.inicio, COALESCE($alias.fin, " . db()->quote(ahora()) . '))';
}

// --- Tarificación ---------------------------------------------------------------
// Se factura en bloques (por defecto 30 min), con un mínimo y unos minutos de cortesía:
//   hasta 35 min => 0,5 h · de 35 a 65 min => 1 h · de 65 a 95 min => 1,5 h…
// Se pueden cambiar definiendo estas constantes en config.php.
defined('TARIFA_BLOQUE_MIN')   || define('TARIFA_BLOQUE_MIN', 30);
defined('TARIFA_MINIMO_MIN')   || define('TARIFA_MINIMO_MIN', 30);
defined('TARIFA_CORTESIA_MIN') || define('TARIFA_CORTESIA_MIN', 5);

/** Segundos reales => segundos facturables según la regla de bloques. */
function segundosFacturables(int|float|null $seg): int
{
    $seg = (int) $seg;
    if ($seg <= 0) {
        return 0;
    }
    $bloque = TARIFA_BLOQUE_MIN * 60;
    $bloques = (int) ceil(max(0, $seg - TARIFA_CORTESIA_MIN * 60) / $bloque);
    return max(TARIFA_MINIMO_MIN * 60, $bloques * $bloque);
}

/** Misma regla en SQL, para totales (recibe la expresión de segundos reales). */
function sqlFacturable(string $segExpr): string
{
    $b = TARIFA_BLOQUE_MIN * 60;
    $c = TARIFA_CORTESIA_MIN * 60;
    $m = TARIFA_MINIMO_MIN * 60;
    return "IF(($segExpr) <= 0, 0, GREATEST($m, CEIL(GREATEST(0, ($segExpr) - $c) / $b) * $b))";
}

/** 3725 => "01:02:05" */
function hms(int $seg): string
{
    $seg = max(0, $seg);
    return sprintf('%02d:%02d:%02d', intdiv($seg, 3600), intdiv($seg % 3600, 60), $seg % 60);
}

/** 3725 => "1 h 02 min" · 300 => "5 min" */
function duracion(int|float|null $seg): string
{
    $seg = (int) round((float) $seg);
    if ($seg < 60) {
        return $seg > 0 ? '< 1 min' : '0 min';
    }
    $h = intdiv($seg, 3600);
    $m = intdiv($seg % 3600, 60);
    return $h > 0 ? sprintf('%d h %02d min', $h, $m) : sprintf('%d min', $m);
}

/** 3725 => "1,03" (horas decimales para informes y CSV) */
function horasDecimal(int|float|null $seg, int $dec = 2): string
{
    return number_format(((float) $seg) / 3600, $dec, ',', '');
}

function dinero(int|float|string|null $valor): string
{
    return number_format((float) $valor, 2, ',', '.') . ' €';
}

/** Acepta "12,5", "12.50", "1.234,56" o "" (=> null). Devuelve false si no es válido. */
function parseDecimal(string $txt): float|null|false
{
    $txt = str_replace([' ', '€'], '', trim($txt));
    if ($txt === '') {
        return null;
    }
    if (str_contains($txt, ',')) {               // formato español: 1.234,56
        $txt = str_replace(['.', ','], ['', '.'], $txt);
    }
    if (!is_numeric($txt) || (float) $txt < 0 || (float) $txt > 99999999) {
        return false;
    }
    return round((float) $txt, 2);
}

/** Valor para un <input> de importe: 45.00 => "45,00" */
function decimalInput(int|float|string|null $v): string
{
    return ($v === null || $v === '') ? '' : number_format((float) $v, 2, ',', '');
}

/** Convierte "2026-12-05T09:30" (datetime-local) en DATETIME o null. */
function parseDatetimeLocal(string $txt): ?string
{
    $d = DateTime::createFromFormat('!Y-m-d\TH:i', $txt) ?: DateTime::createFromFormat('!Y-m-d\TH:i:s', $txt);
    return $d ? $d->format('Y-m-d H:i:s') : null;
}

function datetimeLocal(?string $dt): string
{
    return $dt ? (new DateTime($dt))->format('Y-m-d\TH:i') : '';
}

/** Fecha Y-m-d válida de $_GET o el valor por defecto. */
function fechaParam(string $clave, ?string $porDefecto = null): ?string
{
    $v = $_GET[$clave] ?? '';
    $d = is_string($v) ? DateTime::createFromFormat('!Y-m-d', $v) : false;
    return ($d && $d->format('Y-m-d') === $v) ? $v : $porDefecto;
}

// --- Catálogo de clientes y proyectos -----------------------------------------

/** Clientes que puede ver el usuario (SQL): los laborales y los personales suyos. */
function sqlClienteVisible(string $alias = 'c'): string
{
    return "($alias.personal_de IS NULL OR $alias.personal_de = " . (int) currentUserId() . ')';
}

/** Solo los laborales, o solo los personales del usuario (SQL). */
function sqlClienteAmbito(bool $personal, string $alias = 'c'): string
{
    return $personal ? "$alias.personal_de = " . (int) currentUserId() : "$alias.personal_de IS NULL";
}

/** Clientes sin fichajes, proyectos, bonos ni albaranes (SQL): se pueden borrar sin perder nada. */
function sqlClienteSinUso(string $alias = 'c'): string
{
    return '(' . implode(' AND ', array_map(
        fn ($t) => "NOT EXISTS (SELECT 1 FROM $t x WHERE x.cliente_id = $alias.id)",
        ['fichajes', 'proyectos', 'bonos', 'albaranes']
    )) . ')';
}

/**
 * Vacía la lista de clientes laborales, o la de personales del usuario. Los que tienen trabajos, proyectos o bonos
 * quedan archivados con todo lo suyo; el resto se borra. No toca FileMaker. Devuelve [quitados, de ellos archivados].
 */
function vaciarClientes(bool $personal): array
{
    return enTransaccion(function () use ($personal): array {
        $ambito = sqlClienteAmbito($personal, 'c') . ' AND c.archivado = 0';
        query("SELECT c.id FROM clientes c WHERE $ambito FOR UPDATE")->fetchAll();       // que nadie les fiche a medias
        $borrados = query("DELETE c FROM clientes c WHERE $ambito AND " . sqlClienteSinUso('c'))->rowCount();
        $archivados = query("UPDATE clientes c SET c.activo = 0, c.archivado = 1 WHERE $ambito")->rowCount();
        return [$borrados + $archivados, $archivados];
    });
}

/** Devuelve a la lista un cliente archivado. */
function desarchivarCliente(int $id): void
{
    query('UPDATE clientes SET activo = 1, archivado = 0 WHERE id = :id AND archivado = 1', [':id' => $id]);
}

/** Cliente por su id, o null si no existe o es personal de otro usuario. */
function cliente(int $id): ?array
{
    return query('SELECT c.* FROM clientes c WHERE c.id = :id AND ' . sqlClienteVisible('c'), [':id' => $id])->fetch() ?: null;
}

function proyecto(int $id): ?array
{
    return query('SELECT p.* FROM proyectos p JOIN clientes c ON c.id = p.cliente_id WHERE p.id = :id AND ' . sqlClienteVisible('c'), [':id' => $id])->fetch() ?: null;
}

/**
 * Resuelve el cliente elegido en el buscador:
 *  - si llega un id válido, ese cliente;
 *  - si solo llega texto, busca por nombre exacto (sin distinguir mayúsculas
 *    ni tildes) y, si no existe, lo crea en el catálogo.
 * Con $personal solo valen los clientes personales del usuario, y sin nombre va a «Sin cliente».
 * Devuelve el id o null si no se indicó nada.
 */
function resolverCliente(?int $id, string $nombre, bool $personal = false): ?int
{
    $nombre = trim(preg_replace('/\s+/u', ' ', $nombre));
    if ($personal && $nombre === '') {
        $id = null;
        $nombre = 'Sin cliente';
    }
    if ($id && ($c = cliente($id)) && ($c['personal_de'] !== null) === $personal && ($nombre === '' || mb_strtolower($c['nombre']) === mb_strtolower($nombre))) {
        return (int) $c['id'];
    }
    if ($nombre === '') {
        return null;
    }
    $nombre = mb_substr($nombre, 0, 190);
    $existe = query('SELECT c.id FROM clientes c WHERE c.nombre = :n AND ' . sqlClienteAmbito($personal, 'c') . ' ORDER BY c.activo DESC, c.id LIMIT 1', [':n' => $nombre])->fetchColumn();
    if ($existe) {
        desarchivarCliente((int) $existe);
        return (int) $existe;
    }
    query('INSERT INTO clientes (nombre, personal_de, creado_por) VALUES (:n, :p, :u)', [':n' => $nombre, ':p' => $personal ? currentUserId() : null, ':u' => currentUserId()]);
    return (int) db()->lastInsertId();
}

/** Igual que resolverCliente() pero para un proyecto DEL cliente indicado. */
function resolverProyecto(int $clienteId, ?int $id, string $nombre, ?float $costeHora = null): ?int
{
    $nombre = trim(preg_replace('/\s+/u', ' ', $nombre));
    if ($id && ($p = proyecto($id)) && (int) $p['cliente_id'] === $clienteId
        && ($nombre === '' || mb_strtolower($p['nombre']) === mb_strtolower($nombre))) {
        return (int) $p['id'];
    }
    if ($nombre === '') {
        return null;
    }
    $nombre = mb_substr($nombre, 0, 190);
    $existe = query('SELECT id FROM proyectos WHERE cliente_id = :c AND nombre = :n LIMIT 1', [':c' => $clienteId, ':n' => $nombre])->fetchColumn();
    if ($existe) {
        return (int) $existe;
    }
    query(
        'INSERT INTO proyectos (cliente_id, nombre, coste_hora, creado_por) VALUES (:c, :n, :ch, :u)',
        [':c' => $clienteId, ':n' => $nombre, ':ch' => $costeHora, ':u' => currentUserId()]
    );
    return (int) db()->lastInsertId();
}

/** Si el proyecto aún no tiene tarifa, guarda la indicada en el fichaje. */
function completarTarifaProyecto(?int $proyectoId, ?float $coste): void
{
    if ($proyectoId && $coste !== null) {
        query('UPDATE proyectos SET coste_hora = :ch WHERE id = :id AND coste_hora IS NULL', [':ch' => $coste, ':id' => $proyectoId]);
    }
}

/**
 * Total de segundos dedicados a un proyecto por TODOS los usuarios.
 * Es la única cifra compartida: por eso aquí NO se aplica ownerScope().
 * Solo cuenta fichajes terminados (horas "previas").
 */
function totalProyecto(int $proyectoId): array
{
    $r = query(
        'SELECT COUNT(*) AS fichajes, COALESCE(SUM(TIMESTAMPDIFF(SECOND, inicio, fin)), 0) AS segundos,
                COUNT(DISTINCT usuario_id) AS usuarios
           FROM fichajes WHERE proyecto_id = :p AND fin IS NOT NULL',
        [':p' => $proyectoId]
    )->fetch();
    return array_map('intval', $r);
}

/** Temporizadores en marcha de un usuario (los más recientes primero). */
function temporizadoresActivos(int $usuarioId): array
{
    return query(
        'SELECT f.id, f.inicio, f.descripcion, f.personal, c.nombre AS cliente, p.nombre AS proyecto,
                ' . sqlSegundos('f') . ' AS segundos
           FROM fichajes f
           JOIN clientes c ON c.id = f.cliente_id
      LEFT JOIN proyectos p ON p.id = f.proyecto_id
          WHERE f.usuario_id = :u AND f.fin IS NULL
          ORDER BY f.inicio DESC',
        [':u' => $usuarioId]
    )->fetchAll();
}

/** Terminados sin cerrar porque su cliente no estaba en FileMaker: 'falta' = 1 si sigue sin estar. Los más antiguos primero. */
function fichajesPorCerrar(int $usuarioId): array
{
    return !fmActivo() ? [] : query(
        'SELECT f.id, f.inicio, c.id AS cliente_id, c.nombre AS cliente, c.fm_id IS NULL AS falta
           FROM fichajes f JOIN clientes c ON c.id = f.cliente_id
          WHERE f.usuario_id = :u AND f.por_cerrar = 1 AND f.fin IS NOT NULL AND f.personal = 0
          ORDER BY falta, f.inicio',
        [':u' => $usuarioId]
    )->fetchAll();
}

/** "Cliente · Proyecto" para títulos y eventos del calendario. */
function etiquetaFichaje(array $f): string
{
    return $f['cliente'] . (!empty($f['proyecto']) ? ' · ' . $f['proyecto'] : '');
}

/**
 * Filtros del listado de fichajes (los comparte la exportación CSV).
 * Devuelve [$where, $params, $filtros]. Empieza SIEMPRE por ownerScope().
 */
function filtrosFichajes(): array
{
    [$where, $params] = ownerScope('f');

    $filtros = [
        'desde'     => fechaParam('desde', date('Y-m-01')),
        'hasta'     => fechaParam('hasta'),
        'q'         => trim((string) ($_GET['q'] ?? '')),
        'cliente'   => intParam($_GET, 'cliente'),
        'facturado' => in_array($_GET['facturado'] ?? '', ['si', 'no'], true) ? $_GET['facturado'] : '',
        'tipo'      => is_string($_GET['tipo'] ?? null) && in_array($_GET['tipo'], ['facturable', 'garantia'], true) ? $_GET['tipo'] : '',
        'destino'   => is_string($_GET['destino'] ?? null) && isset(DESTINOS_FICHAJE[$_GET['destino']]) ? $_GET['destino'] : '',
    ];
    // Laboral salvo que se pida otra cosa o se filtre por un cliente personal
    $propio = $filtros['cliente'] && (cliente($filtros['cliente'])['personal_de'] ?? null) !== null;
    $filtros['ambito'] = in_array($_GET['ambito'] ?? '', ['laboral', 'personal', 'todos'], true) ? $_GET['ambito'] : ($propio ? 'personal' : 'laboral');
    if ($filtros['ambito'] !== 'todos') {
        $where .= ' AND f.personal = ' . (int) ($filtros['ambito'] === 'personal');
    }
    if (isset($_GET['desde']) && $_GET['desde'] === '') {
        $filtros['desde'] = null;            // "desde" vacío a propósito = sin límite
    }
    if ($filtros['desde']) {
        $where .= ' AND f.inicio >= :desde';
        $params[':desde'] = $filtros['desde'];
    }
    if ($filtros['hasta']) {
        $where .= ' AND f.inicio < :hasta';
        $params[':hasta'] = date('Y-m-d', strtotime($filtros['hasta'] . ' +1 day'));
    }
    if ($filtros['cliente']) {
        $where .= ' AND f.cliente_id = :cliente';
        $params[':cliente'] = $filtros['cliente'];
    }
    if ($filtros['facturado'] !== '') {          // garantías, tarifas planas y bonos no están pendientes
        $where .= ' AND f.facturado = :facturado AND ' . sqlEsFacturable('f');
        $params[':facturado'] = $filtros['facturado'] === 'si' ? 1 : 0;
    }
    if ($filtros['tipo'] !== '') {
        $where .= $filtros['tipo'] === 'garantia' ? " AND f.tipo = 'garantia'" : " AND f.tipo <> 'garantia'";
    }
    if ($filtros['destino'] !== '') {
        $where .= ' AND ' . sqlDestino('f') . ' = :destino';
        $params[':destino'] = $filtros['destino'];
    }
    if ($filtros['q'] !== '') {
        $like = '%' . addcslashes($filtros['q'], '%_\\') . '%';
        $where .= ' AND (c.nombre LIKE :q1 OR p.nombre LIKE :q2 OR f.descripcion LIKE :q3 OR f.motivo LIKE :q4)';
        $params += [':q1' => $like, ':q2' => $like, ':q3' => $like, ':q4' => $like];
    }
    return [$where, $params, $filtros];
}

/** FROM + JOINs comunes de los listados de fichajes. */
const SQL_FICHAJES_FROM = 'FROM fichajes f
       JOIN clientes c ON c.id = f.cliente_id
  LEFT JOIN proyectos p ON p.id = f.proyecto_id
       JOIN usuarios u ON u.id = f.usuario_id';

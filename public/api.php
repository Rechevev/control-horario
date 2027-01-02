<?php
/**
 * Endpoints JSON para el temporizador (buscador de clientes/proyectos y ping).
 *   api.php?accion=clientes&q=texto
 *   api.php?accion=clientes_fm&q=texto   (los de FileMaker)
 *   POST accion=cliente_fm, fm_id=125    (guarda en la app ese cliente de FileMaker y devuelve su id)
 *   (con &personal=1, clientes y proyectos personales del usuario, sin FileMaker)
 *   api.php?accion=proyectos&cliente_id=5
 *   api.php?accion=cobro&cliente_id=5   (mira en FileMaker si tiene bono o tarifa plana)
 *   api.php?accion=conexion&id=5 | &fichaje=8   (¿ha terminado ya la conexión de AnyDesk?)
 *   api.php?accion=ping           (mantiene viva la sesión con un temporizador abierto)
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function json(mixed $datos): never
{
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

function likeEscape(string $s): string
{
    return addcslashes($s, '%_\\');
}

/** Añade a cada cliente el tipo que se propone y el texto de su saldo de bono. */
function conCobro(array $clientes): array
{
    foreach ($clientes as &$c) {
        if ($c['personal_de'] !== null) {
            $c += ['tipo' => 'facturable', 'saldo' => '', 'suelto' => false];
            continue;
        }
        $cobro = cobroCliente((int) $c['id']);
        $c['tipo']  = $cobro['tipo'];
        $c['saldo'] = textoDestino($cobro);
        $c['suelto'] = fmActivo() && $c['fm_id'] === null;
    }
    return $clientes;
}

if (isPost()) {
    $fmId = intParam($_POST, 'fm_id');
    if (input('accion') !== 'cliente_fm' || !$fmId || !fmActivo()) {
        http_response_code(400);
        json(['error' => 'Acción no válida']);
    }
    try {
        $id = clienteDesdeFm($fmId);
        json($id ? ['item' => conCobro([cliente($id)])[0]] : ['error' => 'Ese cliente ya no está en FileMaker.']);
    } catch (FileMakerError $ex) {
        error_log('FileMaker: ' . $ex->getMessage());
        json(['error' => 'FileMaker no responde. Vuelve a intentarlo.']);
    }
}

switch ($_GET['accion'] ?? '') {

    case 'clientes':
        $q = trim((string) ($_GET['q'] ?? ''));
        $ambito = sqlClienteAmbito(($_GET['personal'] ?? '') === '1', 'c');
        if ($q === '') {
            // Sin texto: los clientes que el usuario ha usado últimamente
            $filas = query(
                "SELECT c.id, c.nombre, c.nif, c.fm_id, c.personal_de
                   FROM clientes c
                   JOIN (SELECT cliente_id, MAX(inicio) AS ult FROM fichajes WHERE usuario_id = :u GROUP BY cliente_id) r
                     ON r.cliente_id = c.id
                  WHERE c.activo = 1 AND $ambito
                  ORDER BY r.ult DESC LIMIT 8",
                [':u' => currentUserId()]
            )->fetchAll();
            json(['recientes' => true, 'items' => conCobro($filas)]);
        }
        $like = likeEscape($q);
        $filas = query(
            "SELECT c.id, c.nombre, c.nif, c.fm_id, c.personal_de FROM clientes c
              WHERE c.activo = 1 AND $ambito AND (nombre LIKE :q1 OR nif LIKE :q2)
              ORDER BY (nombre LIKE :q3) DESC, nombre
              LIMIT 15",
            [':q1' => "%$like%", ':q2' => "$like%", ':q3' => "$like%"]
        )->fetchAll();
        json(['recientes' => false, 'items' => conCobro($filas)]);

    case 'clientes_fm':
        $q = trim((string) ($_GET['q'] ?? ''));
        if (!fmActivo() || mb_strlen($q) < 2) {
            json(['items' => []]);
        }
        session_write_close();      // FileMaker puede tardar: que no bloquee el resto de páginas
        try {
            $filas = fmBuscarClientes($q);
        } catch (FileMakerError $ex) {
            error_log('FileMaker: ' . $ex->getMessage());
            json(['items' => [], 'error' => true]);
        }
        $items = [];
        foreach ($filas as $x) {
            $c = query('SELECT id, nombre, nif, fm_id, personal_de, activo, archivado FROM clientes WHERE fm_id = :f', [':f' => $x['fm']])->fetch();
            if ($c && $c['nombre'] !== $x['nombre']) {       // ha cambiado de nombre en FileMaker
                vincularCliente((int) $c['id'], $x['fm'], $x['nombre']);
                $c['nombre'] = $x['nombre'];
            }
            if (!$c || $c['archivado']) {
                $items[] = $x + ['suelto_id' => sueltoConNombre($x['nombre'])];      // al elegirlo se vincula ese
            } elseif ($c['activo']) {
                $items[] = conCobro([$c])[0];
            }
        }
        json(['items' => $items]);

    case 'proyectos':
        $cid = intParam($_GET, 'cliente_id');
        if (!$cid || !cliente($cid)) {
            json(['items' => []]);
        }
        // Total de horas de cada proyecto: suma de TODOS los usuarios (cifra común)
        $filas = query(
            'SELECT p.id, p.nombre, p.coste_hora,
                    COALESCE(SUM(TIMESTAMPDIFF(SECOND, f.inicio, f.fin)), 0) AS segundos
               FROM proyectos p
          LEFT JOIN fichajes f ON f.proyecto_id = p.id AND f.fin IS NOT NULL
              WHERE p.cliente_id = :c AND p.activo = 1
              GROUP BY p.id, p.nombre, p.coste_hora
              ORDER BY p.nombre',
            [':c' => $cid]
        )->fetchAll();
        foreach ($filas as &$p) {
            $p['segundos'] = (int) $p['segundos'];
            $p['total']    = duracion($p['segundos']);
            $p['coste']    = decimalInput($p['coste_hora']);
        }
        json(['items' => $filas]);

    case 'cobro':
        $cid = intParam($_GET, 'cliente_id');
        if (!$cid || (cliente($cid) ?? ['personal_de' => 1])['personal_de'] !== null) {
            json(['error' => 'Cliente no válido']);
        }
        session_write_close();      // FileMaker puede tardar: que no bloquee el resto de páginas
        $cobro = detectarCobro($cid);
        json(['tipo' => $cobro['tipo'], 'texto' => $cobro['aviso'] ?? textoDestino($cobro), 'aviso' => $cobro['aviso'] !== null,
            'sincronizar' => $cobro['aviso'] === AVISO_SIN_VINCULO ? "clientes_sincronizar.php?id=$cid" : null]);

    case 'conexion':
        $fid = intParam($_GET, 'fichaje');
        $fin = $fid && findOwned('fichajes', $fid)
            ? conexionesDeFichaje($fid)['fin']
            : (conexionPropia(intParam($_GET, 'id'))['fin'] ?? null);
        json(['fin' => $fin ? fecha($fin, 'H:i') : null]);

    case 'ping':
        json(['ok' => true, 'hora' => ahora()]);

    default:
        http_response_code(400);
        json(['error' => 'Acción no válida']);
}

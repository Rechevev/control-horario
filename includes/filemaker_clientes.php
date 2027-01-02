<?php
declare(strict_types=1);

/**
 * =============================================================================
 *  CLIENTES DE FILEMAKER
 * =============================================================================
 *  Manda FileMaker: la app copia sus clientes (número y nombre) y los une por el número,
 *  clientes.fm_id. Un cliente nuevo puede fichar antes de tener ficha allí, pero no se
 *  factura nada suyo hasta crearla y sincronizar. Los clientes personales (personal_de)
 *  no intervienen en nada de esto. Solo se lee la presentación ClienteLista; la
 *  presentación Clientes tiene datos bancarios y no se usa.
 * =============================================================================
 */

const AVISO_SIN_VINCULO = 'Este cliente todavía no está en FileMaker. El tiempo se guarda, pero no se puede facturar hasta crear allí su ficha y sincronizar.';
const FORMAS_JURIDICAS = ['sociedad limitada unipersonal' => 'slu', 'sociedad limitada' => 'sl', 'sociedad anonima' => 'sa',
    's l u' => 'slu', 's l l' => 'sll', 's l p' => 'slp', 's a u' => 'sau', 's a l' => 'sal', 's l' => 'sl', 's a' => 'sa', 'c b' => 'cb'];

/** Texto para una búsqueda de FileMaker: los caracteres con significado allí van con barra delante. */
function fmLiteral(string $t): string
{
    return preg_replace('/([\\\\@*#?!=<>"~≤≥…])/u', '\\\\$1', $t);
}

/** Nombre sin lo que suele cambiar de un sitio a otro: «Pérez  e Hijos, S.L.» => «perez e hijos sl». */
function claveNombre(string $nombre): string
{
    $n = strtr(mb_strtolower($nombre), ['á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
        'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i', 'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'ç' => 'c',
        '.' => '', "'" => '', '’' => '', '´' => '', '`' => '']);
    $n = trim(preg_replace('/[^\p{L}\p{N}&+]+/u', ' ', $n));
    foreach (FORMAS_JURIDICAS as $larga => $corta) {
        if (str_ends_with($n, " $larga")) {
            return substr($n, 0, -strlen($larga)) . $corta;
        }
    }
    return $n;
}

/** claveNombre() sin la forma jurídica, para buscar parecidos. */
function raizNombre(string $nombre): string
{
    return preg_replace('/ (sl|slu|sll|slp|sa|sau|sal|cb|sc|scoop)$/', '', claveNombre($nombre));
}

/** Clientes de FileMaker con palabras que empiezan así: [['fm' => n.º, 'nombre' => ...], ...]. */
function fmBuscarClientes(string $texto, int $max = 15): array
{
    $filas = array_map(
        fn ($r) => ['fm' => (int) $r['fieldData']['__pKCliente'], 'nombre' => trim((string) $r['fieldData']['NombreEmpresa'])],
        fmBuscar('clientes', 'ClienteLista', ['NombreEmpresa' => fmLiteral($texto)])
    );
    $filas = array_filter($filas, fn ($c) => $c['fm'] > 0 && $c['nombre'] !== '');
    // Primero los que empiezan por lo escrito
    $clave = claveNombre($texto);
    usort($filas, fn ($a, $b) => [!str_starts_with(claveNombre($a['nombre']), $clave), $a['nombre']] <=> [!str_starts_with(claveNombre($b['nombre']), $clave), $b['nombre']]);
    return array_slice($filas, 0, $max);
}

/** El único cliente de FileMaker que se llama así, sin contar tildes, puntuación ni «S.L.» o «SL». Null si no hay ninguno o hay varios. */
function fmMismoCliente(string $nombre): ?array
{
    $r = array_filter(fmBuscarClientes(raizNombre($nombre) ?: $nombre, 500), fn ($x) => claveNombre($x['nombre']) === claveNombre($nombre));
    return count($r) === 1 ? reset($r) : null;
}

/** Todos los clientes de FileMaker: [n.º => nombre]. Falla si no ha llegado la lista entera. */
function fmTodosLosClientes(): array
{
    $todos = [];
    $n = 0;
    $fm = fmAbrir('clientes');
    try {
        $total = $fm->total('ClienteLista');
        foreach ($fm->registros('ClienteLista', pagina: 1000) as $r) {
            $n++;
            $nombre = trim((string) $r['fieldData']['NombreEmpresa']);
            if ((int) $r['fieldData']['__pKCliente'] > 0 && $nombre !== '') {
                $todos[(int) $r['fieldData']['__pKCliente']] = mb_substr($nombre, 0, 190);
            }
        }
    } finally {
        fmCerrar([$fm]);
    }
    if ($n < $total || !$todos) {
        throw new FileMakerError('FileMaker no ha devuelto la lista de clientes completa. No se ha cambiado nada.', -1);
    }
    return $todos;
}

/** Clientes laborales activos que aún no están en FileMaker: [id => nombre]. Con $archivados, también los quitados de la lista que tienen trabajos. */
function clientesSinVincular(bool $archivados = false): array
{
    return query('SELECT id, nombre FROM clientes WHERE fm_id IS NULL AND personal_de IS NULL AND (activo = 1' . ($archivados ? ' OR archivado = 1' : '') . ') ORDER BY nombre')->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** El único cliente sin vincular que se llama así, o null si no hay ninguno o hay varios. */
function sueltoConNombre(string $nombre): ?int
{
    static $porClave = null;
    if ($porClave === null) {
        $porClave = [];
        foreach (clientesSinVincular(true) as $id => $n) {
            $porClave[claveNombre($n)][] = (int) $id;
        }
    }
    $ids = $porClave[claveNombre($nombre)] ?? [];
    return count($ids) === 1 ? $ids[0] : null;
}

/**
 * Cliente de la app que corresponde a ese número de FileMaker. Si aún no hay ninguno, vincula el que
 * se llama igual o lo crea. Devuelve su id, o null si el número no existe allí. Lanza FileMakerError.
 */
function clienteDesdeFm(int $fmId): ?int
{
    $busca = fn () => query('SELECT id FROM clientes WHERE fm_id = :f', [':f' => $fmId])->fetchColumn();
    if ($id = $busca()) {
        desarchivarCliente((int) $id);
        return (int) $id;
    }
    $nombre = fmNombreCliente($fmId);
    if ($nombre === null || $nombre === '') {
        return null;
    }
    try {
        $suelto = sueltoConNombre($nombre);
        if ($suelto && vincularCliente($suelto, $fmId, $nombre)) {
            return $suelto;
        }
        query('INSERT INTO clientes (nombre, fm_id, creado_por) VALUES (:n, :f, :u)', [':n' => mb_substr($nombre, 0, 190), ':f' => $fmId, ':u' => currentUserId()]);
        return (int) db()->lastInsertId();
    } catch (PDOException $ex) {
        // Otra petición lo ha vinculado a la vez: vale ese
        return $ex->getCode() === '23000' && ($id = $busca()) ? (int) $id : throw $ex;
    }
}

/**
 * Une un cliente de la app que no estaba en FileMaker con el que tiene ese número. Si ese número ya es
 * de otro cliente de la app, le pasa sus fichajes, proyectos y datos, y desaparece. Devuelve el id que queda.
 */
function unirConFm(int $clienteId, int $fmId, string $nombre): int
{
    return enTransaccion(function () use ($clienteId, $fmId, $nombre): int {
        if (!query('SELECT 1 FROM clientes WHERE id = :c AND fm_id IS NULL AND personal_de IS NULL FOR UPDATE', [':c' => $clienteId])->fetchColumn()) {
            throw new RuntimeException('El cliente ya estaba sincronizado.');
        }
        $otro = (int) query('SELECT id FROM clientes WHERE fm_id = :f FOR UPDATE', [':f' => $fmId])->fetchColumn();
        if (!$otro) {
            vincularCliente($clienteId, $fmId, $nombre);
            return $clienteId;
        }
        $de = [':de' => $clienteId, ':a' => $otro];
        // Proyectos con el mismo nombre en los dos: se queda el del cliente de FileMaker
        query('UPDATE fichajes f JOIN proyectos p ON p.id = f.proyecto_id JOIN proyectos q ON q.nombre = p.nombre AND q.cliente_id = :a
                  SET f.proyecto_id = q.id WHERE p.cliente_id = :de', $de);
        query('DELETE p FROM proyectos p JOIN proyectos q ON q.nombre = p.nombre AND q.cliente_id = :a WHERE p.cliente_id = :de', $de);
        foreach (['proyectos', 'fichajes', 'bonos', 'albaranes'] as $tabla) {
            query("UPDATE $tabla SET cliente_id = :a WHERE cliente_id = :de", $de);
        }
        query('UPDATE clientes a JOIN clientes d ON d.id = :de
                  SET a.nif = COALESCE(a.nif, d.nif), a.email = COALESCE(a.email, d.email), a.telefono = COALESCE(a.telefono, d.telefono),
                      a.notas = COALESCE(a.notas, d.notas), a.cuota_mensual = COALESCE(a.cuota_mensual, d.cuota_mensual), a.activo = 1, a.archivado = 0
                WHERE a.id = :a', $de);
        query('DELETE FROM clientes WHERE id = :de', [':de' => $clienteId]);
        return $otro;
    });
}

/**
 * Deja los clientes laborales de la app como están en FileMaker. Devuelve cuántos han entrado (nuevos), cambiado de
 * nombre (nombres), se han unido con los que esperaban en la app (unidos) y ya no están allí (bajas). Lanza FileMakerError.
 */
function sincronizarClientes(): array
{
    set_time_limit(180);
    $todos = fmTodosLosClientes();
    $tengo = query('SELECT fm_id, nombre FROM clientes WHERE fm_id IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR);
    $bajas = array_keys(array_diff_key($tengo, $todos));
    if (count($bajas) > 10 && count($bajas) > count($tengo) / 5) {
        throw new FileMakerError('En FileMaker faltan ' . count($bajas) . ' de los ' . count($tengo) . ' clientes que tenía la aplicación. Parece otro archivo: no se ha cambiado nada.', -1);
    }
    $unidos = 0;
    foreach (emparejarClientes(clientesSinVincular(true), $todos) as $id => $p) {
        if ($p['seguro'] !== null) {
            unirConFm((int) $id, $p['seguro'], $todos[$p['seguro']]);
            $unidos++;
        }
    }
    return enTransaccion(function () use ($todos, $bajas, $unidos): array {
        $tengo = query('SELECT fm_id, nombre FROM clientes WHERE fm_id IS NOT NULL FOR UPDATE')->fetchAll(PDO::FETCH_KEY_PAIR);
        $nombres = array_filter(array_intersect_key($todos, $tengo), fn ($n, $fm) => $n !== $tengo[$fm], ARRAY_FILTER_USE_BOTH);
        foreach ($nombres as $fm => $n) {
            query('UPDATE clientes SET nombre = :n WHERE fm_id = :f', [':n' => $n, ':f' => $fm]);
        }
        $nuevos = array_diff_key($todos, $tengo);
        foreach (array_chunk($nuevos, 500, true) as $grupo) {
            $valores = [];
            foreach ($grupo as $fm => $n) {
                array_push($valores, $n, $fm, currentUserId());
            }
            db()->prepare('INSERT INTO clientes (nombre, fm_id, creado_por) VALUES ' . implode(', ', array_fill(0, count($grupo), '(?, ?, ?)'))
                . ' ON DUPLICATE KEY UPDATE nombre = VALUES(nombre)')->execute($valores);
        }
        // Borrados en FileMaker: los que no se han usado desaparecen y los demás quedan sin ficha, así que no se pueden facturar
        foreach ($bajas as $fm) {
            query('DELETE c FROM clientes c WHERE c.fm_id = :f AND ' . sqlClienteSinUso('c'), [':f' => $fm]);
            query('UPDATE clientes SET fm_id = NULL, fm_tarifa = 0 WHERE fm_id = :f', [':f' => $fm]);
        }
        // Los que se quitaron de la lista vuelven a ella, con sus trabajos
        $vuelven = query('UPDATE clientes SET activo = 1, archivado = 0 WHERE archivado = 1 AND fm_id IS NOT NULL')->rowCount();
        return ['nuevos' => count($nuevos) + $vuelven, 'nombres' => count($nombres), 'unidos' => $unidos, 'bajas' => count($bajas)];
    });
}

/**
 * Busca a cada cliente de la app ($sueltos, id => nombre) el suyo entre los de FileMaker ($todos, n.º => nombre). Por id:
 *   seguro    n.º, si solo uno se llama igual (sin contar tildes, puntuación ni «S.L.» o «SL»)
 *   opciones  [n.º => nombre] de los parecidos, los mejores primero
 */
function emparejarClientes(array $sueltos, array $todos): array
{
    if (!$sueltos) {
        return [];
    }
    $porClave = $porPalabra = $raices = [];
    foreach ($todos as $fm => $nombre) {
        $porClave[claveNombre($nombre)][] = $fm;
        $raices[$fm] = raizNombre($nombre);
        foreach (array_unique(explode(' ', $raices[$fm])) as $p) {
            if (strlen($p) > 2) {
                $porPalabra[$p][] = $fm;
            }
        }
    }
    $iguales = array_count_values(array_map('claveNombre', $sueltos));
    $r = [];
    foreach ($sueltos as $id => $nombre) {
        $clave = claveNombre($nombre);
        $raiz = raizNombre($nombre);
        $mismos = $porClave[$clave] ?? [];
        $puntos = array_fill_keys($mismos, 1000.0);
        foreach (array_unique(explode(' ', $raiz)) as $p) {
            $con = $porPalabra[$p] ?? [];
            foreach (count($con) <= 300 ? $con : [] as $fm) {       // «servicios» y similares no distinguen a nadie
                if (!isset($puntos[$fm])) {
                    similar_text($raiz, $raices[$fm], $parecido);
                    $puntos[$fm] = $parecido;
                }
            }
        }
        $puntos = array_filter($puntos, fn ($x) => $x >= 45);
        arsort($puntos);
        $opciones = [];
        foreach (array_slice(array_keys($puntos), 0, 6) as $fm) {
            $opciones[$fm] = $todos[$fm];
        }
        $r[$id] = ['seguro' => count($mismos) === 1 && $iguales[$clave] === 1 ? $mismos[0] : null, 'opciones' => $opciones];
    }
    return $r;
}

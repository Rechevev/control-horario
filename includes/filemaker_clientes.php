<?php
declare(strict_types=1);

/**
 * =============================================================================
 *  CLIENTES DE FILEMAKER
 * =============================================================================
 *  El buscador de la app mira también en FileMaker. Al elegir un cliente de allí se
 *  guarda en la tabla clientes con su número (fm_id), que es lo que los une: el nombre
 *  puede ser distinto en cada sitio. Solo lee la presentación ClienteLista (número y
 *  nombre); la presentación Clientes tiene datos bancarios y no se usa.
 * =============================================================================
 */

const AVISO_SIN_VINCULO = 'Este cliente no está vinculado con FileMaker. Elige cuál es para poder ver su bono o su tarifa plana.';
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

/** Todos los clientes de FileMaker: [n.º => nombre]. */
function fmTodosLosClientes(): array
{
    $todos = [];
    $fm = fmAbrir('clientes');
    try {
        foreach ($fm->registros('ClienteLista', pagina: 1000) as $r) {
            $nombre = trim((string) $r['fieldData']['NombreEmpresa']);
            if ((int) $r['fieldData']['__pKCliente'] > 0 && $nombre !== '') {
                $todos[(int) $r['fieldData']['__pKCliente']] = $nombre;
            }
        }
    } finally {
        fmCerrar([$fm]);
    }
    return $todos;
}

/** Clientes activos de la app sin número de FileMaker: [id => nombre]. */
function clientesSinVincular(): array
{
    return query('SELECT id, nombre FROM clientes WHERE fm_id IS NULL AND activo = 1 ORDER BY nombre')->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** El único cliente sin vincular que se llama así, o null si no hay ninguno o hay varios. */
function sueltoConNombre(string $nombre): ?int
{
    static $porClave = null;
    if ($porClave === null) {
        foreach (clientesSinVincular() as $id => $n) {
            $porClave[claveNombre($n)][] = (int) $id;
        }
        $porClave ??= [];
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
        return (int) $id;
    }
    $nombre = fmNombreCliente($fmId);
    if ($nombre === null || $nombre === '') {
        return null;
    }
    try {
        $suelto = sueltoConNombre($nombre);
        if ($suelto && vincularCliente($suelto, $fmId)) {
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
 * Busca a cada cliente de la app ($sueltos, id => nombre) el suyo entre los de FileMaker ($todos, n.º => nombre).
 * $usados: n.º => nombre del cliente de la app que ya lo tiene. Devuelve, por id:
 *   seguro    n.º, si solo uno se llama igual (sin contar tildes, puntuación ni «S.L.» o «SL»)
 *   opciones  [n.º => nombre] de los parecidos, los mejores primero
 *   repetido  nombre del cliente de la app que ya está vinculado con el suyo
 */
function emparejarClientes(array $sueltos, array $todos, array $usados): array
{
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
    $iguales = array_count_values(array_map(claveNombre(...), $sueltos));
    $r = [];
    foreach ($sueltos as $id => $nombre) {
        $clave = claveNombre($nombre);
        $raiz = raizNombre($nombre);
        $mismos = $porClave[$clave] ?? [];
        $libres = array_values(array_filter($mismos, fn ($fm) => !isset($usados[$fm])));
        $puntos = array_fill_keys($libres, 1000.0);
        foreach (array_unique(explode(' ', $raiz)) as $p) {
            $con = $porPalabra[$p] ?? [];
            foreach (count($con) <= 300 ? $con : [] as $fm) {       // «servicios» y similares no distinguen a nadie
                if (!isset($usados[$fm]) && !isset($puntos[$fm])) {
                    similar_text($raiz, $raices[$fm], $parecido);
                    $puntos[$fm] = $parecido;
                }
            }
        }
        $puntos = array_filter($puntos, fn ($x) => $x >= 45);
        arsort($puntos);
        $r[$id] = [
            'seguro'   => count($mismos) === 1 && $libres && $iguales[$clave] === 1 ? $libres[0] : null,
            'opciones' => array_intersect_key(array_replace(array_slice($puntos, 0, 6, true), $todos), array_slice($puntos, 0, 6, true)),
            'repetido' => $mismos && !$libres ? $usados[$mismos[0]] : null,
        ];
    }
    return $r;
}

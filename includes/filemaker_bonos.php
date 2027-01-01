<?php
declare(strict_types=1);

/**
 * =============================================================================
 *  BONOS Y TARIFAS PLANAS LEÍDOS DE FILEMAKER
 * =============================================================================
 *  Con FM_BONOS = true en config.php, los bonos son los de FileMaker. La tabla
 *  bonos guarda una copia de cada uno y el reparto de horas funciona igual:
 *     saldo = límite - horasTotales de FileMaker - horas de la app aún sin anotar allí
 *  Por eso minutos_previos = horasTotales menos lo que la app sabe que ya está
 *  anotado (bono_consumos.anotado). Este archivo solo LEE de FileMaker; lo que
 *  escribe está en filemaker_escritura.php.
 * =============================================================================
 */

function fmActivo(): bool
{
    return defined('FM_BONOS') && FM_BONOS && FileMaker::configurado();
}

/** Bonos que cuentan (SQL): los de FileMaker si está activo; si no, los de la app. */
function sqlBonoValido(string $alias = 'b'): string
{
    return $alias . '.fm_id IS ' . (fmActivo() ? 'NOT NULL' : 'NULL');
}

/** ¿Sus horas ya están (o pueden estar) en FileMaker? Entonces no se cambian aquí sin corregirlas allí. */
function fichajeAnotado(int $fichajeId): bool
{
    return (bool) query(
        "SELECT 1 FROM bono_consumos WHERE fichaje_id = :f AND anotado = 1
          UNION SELECT 1 FROM fm_lineas WHERE fichaje_id = :f2 AND estado <> 'pendiente' LIMIT 1",
        [':f' => $fichajeId, ':f2' => $fichajeId]
    )->fetchColumn();
}

const AVISO_ANOTADO = 'Esta intervención ya está anotada en FileMaker. Para cambiarla, corrígela allí y márcala aquí como «Por anotar».';

/** Abre un archivo; con FM_SUFIJO, el de la copia de pruebas ('bonos' => 'bonos_pruebas'). */
function fmAbrir(string $archivo): FileMaker
{
    return FileMaker::desdeConfig($archivo . (defined('FM_SUFIJO') ? FM_SUFIJO : ''));
}

/** Lee registros de un archivo y cierra la sesión. */
function fmBuscar(string $archivo, string $presentacion, array $criterio): array
{
    $fm = fmAbrir($archivo);
    try {
        return $fm->buscar($presentacion, $criterio);
    } finally {
        try {
            $fm->cerrar();
        } catch (FileMakerError) {      // caducará sola; lo leído es válido
        }
    }
}

function nombreNormalizado(string $n): string
{
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $n)));
}

/** Nombre del cliente con ese número en FileMaker, o null si no existe. */
function fmNombreCliente(int $fmId): ?string
{
    $r = fmBuscar('clientes', 'ClienteLista', ['__pKCliente' => "==$fmId"]);
    return $r ? trim((string) $r[0]['fieldData']['NombreEmpresa']) : null;
}

/** N.º del cliente en FileMaker. Si aún no se conoce, lo busca por su nombre exacto y lo guarda. */
function fmIdCliente(int $clienteId): ?int
{
    $c = cliente($clienteId);
    if ($c['fm_id'] !== null) {
        return (int) $c['fm_id'];
    }
    // Los caracteres con significado en las búsquedas de FileMaker van con barra delante
    $nombre = preg_replace('/([\\\\@*#?!=<>"~≤≥…])/u', '\\\\$1', $c['nombre']);
    $r = array_filter(
        fmBuscar('clientes', 'ClienteLista', ['NombreEmpresa' => "==$nombre"]),
        fn ($x) => nombreNormalizado((string) $x['fieldData']['NombreEmpresa']) === nombreNormalizado($c['nombre'])
    );
    if (count($r) !== 1) {          // ninguno, o dos iguales: lo indica el admin en su ficha
        return null;
    }
    $fmId = (int) reset($r)['fieldData']['__pKCliente'];
    return vincularCliente($clienteId, $fmId) ? $fmId : null;
}

/** Guarda el vínculo, salvo que ese número ya sea de otro cliente. */
function vincularCliente(int $clienteId, int $fmId): bool
{
    if ($fmId <= 0 || query('SELECT 1 FROM clientes WHERE fm_id = :f AND id <> :c', [':f' => $fmId, ':c' => $clienteId])->fetchColumn()) {
        return false;
    }
    query('UPDATE clientes SET fm_id = :f WHERE id = :c', [':f' => $fmId, ':c' => $clienteId]);
    return true;
}

/** Copia un bono de FileMaker. Los cerrados solo interesan si la app ya los tenía. */
function guardarBonoFm(int $clienteId, array $r): void
{
    $d = $r['fieldData'];
    $fmId = (int) $r['recordId'];
    $abierto = (int) FileMaker::numero($d['isEstadoBono']) === 1;
    $minutos = (int) round((FileMaker::numero($d['LimiteHorasBono']) ?? BONO_HORAS) * 60);
    $id = query('SELECT id FROM bonos WHERE fm_id = :f', [':f' => $fmId])->fetchColumn();
    if ((!$id && !$abierto) || $minutos <= 0) {
        return;
    }
    $anotados = $id ? (int) query('SELECT COALESCE(SUM(minutos), 0) FROM bono_consumos WHERE bono_id = :b AND anotado = 1', [':b' => $id])->fetchColumn() : 0;
    $datos = [
        ':c' => $clienteId, ':co' => trim((string) $d['numeroBono']) ?: "FM-$fmId", ':f' => FileMaker::fecha($d['fechaCreacion']) ?? date('Y-m-d'),
        ':m' => $minutos, ':mp' => (int) round((FileMaker::numero($d['horasTotales']) ?? 0) * 60) - $anotados,
        ':i' => FileMaker::numero($d['ImporteBono']), ':a' => (int) $abierto, ':l' => ahora(), ':al' => trim((string) $d['id_Albaran']) ?: null,
    ];
    $id
        ? query('UPDATE bonos SET cliente_id = :c, codigo = :co, fecha = :f, minutos = :m, minutos_previos = :mp, importe = :i, activo = :a, fm_leido = :l, fm_albaran = :al WHERE id = :id', $datos + [':id' => $id])
        : query('INSERT INTO bonos (cliente_id, codigo, fecha, minutos, minutos_previos, importe, activo, fm_leido, fm_albaran, fm_id, creado_por)
                 VALUES (:c, :co, :f, :m, :mp, :i, :a, :l, :al, :fm, :u)', $datos + [':fm' => $fmId, ':u' => currentUserId()]);
}

/**
 * Pone al día los bonos de un cliente. Devuelve null si ha ido bien o el motivo si no.
 * Dentro de una misma petición solo lee una vez, salvo con $releer.
 */
function sincronizarBonos(int $clienteId, bool $releer = false): ?string
{
    static $hechos = [];
    if (!$releer && array_key_exists($clienteId, $hechos)) {
        return $hechos[$clienteId];
    }
    try {
        $fmId = fmIdCliente($clienteId);
        if ($fmId === null) {
            return $hechos[$clienteId] = 'Este cliente no está vinculado con FileMaker. Un administrador puede indicar su número en la ficha del cliente.';
        }
        $filas = fmBuscar('bonos', 'BonosDeClientes', ['id_Cliente' => "==$fmId"]);
    } catch (FileMakerError $ex) {
        error_log('FileMaker: ' . $ex->getMessage());
        return $hechos[$clienteId] = 'No se han podido leer los bonos de FileMaker. Comprueba que estás en la red de la oficina o en la VPN y vuelve a intentarlo.';
    }
    enTransaccion(function () use ($clienteId, $filas): void {
        query('SELECT id FROM clientes WHERE id = :c FOR UPDATE', [':c' => $clienteId]);
        // Los que ya no aparezcan (borrados o cambiados de cliente) quedan cerrados
        query('UPDATE bonos SET activo = 0 WHERE cliente_id = :c AND fm_id IS NOT NULL', [':c' => $clienteId]);
        foreach ($filas as $r) {
            guardarBonoFm($clienteId, $r);
        }
        reconocerBonoPedido($clienteId);
    });
    return $hechos[$clienteId] = null;
}

/** Tarifas planas abiertas del cliente: [['registro', 'numero', 'inicio', 'fin', 'minutos', 'tipo'], ...]. Lanza FileMakerError. */
function tarifasAbiertas(int $clienteId): array
{
    $fmId = fmIdCliente($clienteId);
    $filas = $fmId === null ? [] : fmBuscar('tarifasplanas', 'TarifasPlanas', ['_fKCliente' => "==$fmId", 'isEstadoTarifa' => '==1']);
    query('UPDATE clientes SET fm_tarifa = :t WHERE id = :c', [':t' => (int) (bool) $filas, ':c' => $clienteId]);
    return array_map(fn ($r) => [
        'registro' => (int) $r['recordId'],
        'numero'  => (string) $r['fieldData']['__pKTarifaPlana'],
        'inicio'  => FileMaker::fecha($r['fieldData']['FechaInicio']),
        'fin'     => FileMaker::fecha($r['fieldData']['FechaFinalizacion']),
        'minutos' => (int) round((FileMaker::numero($r['fieldData']['HorasTotales']) ?? 0) * 60),
        'tipo'    => trim((string) $r['fieldData']['Tipo']),
    ], $filas);
}

/**
 * Mira ahora en FileMaker si el cliente tiene bono o tarifa plana. Devuelve cobroCliente()
 * y 'aviso': por qué no se ha podido comprobar, o null. Sin FileMaker, lo que hay en la app.
 */
function detectarCobro(int $clienteId): array
{
    $aviso = null;
    if (fmActivo() && ($aviso = sincronizarBonos($clienteId)) === null) {
        try {
            tarifasAbiertas($clienteId);
        } catch (FileMakerError $ex) {
            error_log('FileMaker: ' . $ex->getMessage());
            $aviso = 'No se ha podido leer la tarifa plana de FileMaker.';
        }
    }
    return cobroCliente($clienteId) + ['aviso' => $aviso];
}

/** La última tarifa plana que ya había empezado ese día (AAAA-MM-DD), o la última si ninguna. */
function ultimaTarifa(array $tarifas, string $dia): ?array
{
    usort($tarifas, fn ($a, $b) => [$b['inicio'] ?? '', (int) $b['numero']] <=> [$a['inicio'] ?? '', (int) $a['numero']]);
    foreach ($tarifas as $t) {
        if (($t['inicio'] ?? '') <= $dia) {
            return $t;
        }
    }
    return $tarifas[0] ?? null;
}

/** "Tarifa 104, hasta el 31/05/2027: lleva 14 h." */
function textoTarifa(?array $t, string $dia): string
{
    return $t ? "Tarifa {$t['numero']}" . ($t['fin'] ? ', hasta el ' . fecha($t['fin'], 'd/m/Y') : '') . ': lleva ' . horasMin($t['minutos']) . '.'
        . ($t['fin'] && $t['fin'] < $dia ? ' Está caducada: comprueba en FileMaker si falta la nueva.' : '')
        : 'No tiene ninguna tarifa plana abierta en FileMaker.';
}

/**
 * Lee de una vez todos los bonos y tarifas abiertos y vincula por nombre a los clientes.
 * Devuelve ['bonos' => n, 'tarifas' => n, 'sin' => [nombres que no están en la app]].
 */
function sincronizarTodo(): array
{
    $bonos = fmBuscar('bonos', 'BonosDeClientes', ['isEstadoBono' => '==1']);
    $tarifas = fmBuscar('tarifasplanas', 'TarifasPlanas', ['isEstadoTarifa' => '==1']);

    return enTransaccion(function () use ($bonos, $tarifas): array {
        $porFm = $porNombre = $sin = [];
        foreach (query('SELECT id, nombre, fm_id FROM clientes FOR UPDATE')->fetchAll() as $c) {
            $c['fm_id'] !== null ? $porFm[(int) $c['fm_id']] = (int) $c['id'] : $porNombre[nombreNormalizado($c['nombre'])][] = (int) $c['id'];
        }
        // Nombres repetidos en FileMaker con distinto número: no se adivina cuál es
        $numeros = [];
        $datos = [];
        foreach ([[$bonos, 'id_Cliente', 'bonos_CLIENTES::NombreEmpresa', 'b'], [$tarifas, '_fKCliente', 'tarifaPlana_CLIENTES::NombreEmpresa', 't']] as [$filas, $clave, $campo, $que]) {
            foreach ($filas as $r) {
                $fmId = (int) $r['fieldData'][$clave];
                if ($fmId > 0) {
                    $nombre = trim((string) $r['fieldData'][$campo]);
                    $numeros[nombreNormalizado($nombre)][$fmId] = true;
                    $datos[] = [$que, $fmId, $nombre, $r];
                }
            }
        }
        query('UPDATE bonos SET activo = 0 WHERE fm_id IS NOT NULL');
        query('UPDATE clientes SET fm_tarifa = 0 WHERE fm_tarifa = 1');
        $n = ['b' => 0, 't' => 0];
        foreach ($datos as [$que, $fmId, $nombre, $r]) {
            $k = nombreNormalizado($nombre);
            if (!isset($porFm[$fmId]) && count($porNombre[$k] ?? []) === 1 && count($numeros[$k]) === 1
                && vincularCliente($porNombre[$k][0], $fmId)) {
                $porFm[$fmId] = $porNombre[$k][0];
            }
            $cid = $porFm[$fmId] ?? null;
            if ($cid === null) {
                $sin[$fmId] = $nombre === '' ? "n.º $fmId" : "$nombre (n.º $fmId)";
                continue;
            }
            $n[$que]++;
            $que === 'b' ? guardarBonoFm($cid, $r) : query('UPDATE clientes SET fm_tarifa = 1 WHERE id = :c', [':c' => $cid]);
        }
        sort($sin);
        return ['bonos' => $n['b'], 'tarifas' => $n['t'], 'sin' => $sin];
    });
}

<?php
declare(strict_types=1);

/**
 * =============================================================================
 *  TIPO DE INTERVENCIÓN, BONOS DE HORAS Y ALBARANES
 * =============================================================================
 *  Cada fichaje es de un tipo, y solo se factura aparte lo que corresponde:
 *   - facturable:   todas sus horas facturables.
 *   - garantia:     nada; el tiempo se contabiliza.
 *   - tarifa_plana: nada; el tiempo se contabiliza como parte de la tarifa.
 *   - bono:         sus horas facturables se descuentan del bono del cliente.
 *                   Si no caben, se pregunta: bono nuevo (con su albarán) o
 *                   facturar aparte la diferencia.
 *  Los bonos y albaranes son del cliente, no de un técnico: los ven todos y
 *  cualquiera puede crearlos; modificar y borrar es del admin.
 * =============================================================================
 */

const TIPOS_FICHAJE = [
    'facturable'   => 'Facturable',
    'garantia'     => 'Garantía',
    'tarifa_plana' => 'Tarifa plana',
    'bono'         => 'Bono de horas',
];

/** Adónde va cada intervención: para filtrar y descargar la tabla. */
const DESTINOS_FICHAJE = [
    'parte'        => 'Parte',
    'bono'         => 'Bono',
    'tarifa_plana' => 'Tarifa plana',
    'ninguno'      => 'Sin parte',
];
/** Dónde ha sido una intervención que va a un parte. */
const LUGARES_PARTE = ['remoto' => 'En remoto', 'taller' => 'En el taller', 'domicilio' => 'A domicilio'];
/** Precio propuesto de una salida a domicilio; se puede cambiar al cerrar. */
const PRECIO_SALIDA = 30.0;

// Se pueden cambiar definiendo estas constantes en config.php
defined('BONO_HORAS')     || define('BONO_HORAS', 10);
defined('EMPRESA_NOMBRE') || define('EMPRESA_NOMBRE', '');   // cabecera del albarán
defined('EMPRESA_DATOS')  || define('EMPRESA_DATOS', '');

/** 90 => "1,5 h" */
function horasMin(int|float|string|null $min): string
{
    return rtrim(rtrim(number_format((float) $min / 60, 2, ',', '.'), '0'), ',') . ' h';
}

/** Ejecuta $fn en una transacción; si falla, no queda nada a medias. */
function enTransaccion(callable $fn): mixed
{
    db()->beginTransaction();
    try {
        $r = $fn();
        db()->commit();
        return $r;
    } catch (Throwable $ex) {
        db()->rollBack();
        throw $ex;
    }
}

// --- Qué se factura de cada fichaje -------------------------------------------

/** Minutos de un fichaje ya descontados de bonos. */
function sqlMinutosBono(string $alias = 'f'): string
{
    return "COALESCE((SELECT SUM(bc.minutos) FROM bono_consumos bc WHERE bc.fichaje_id = $alias.id), 0)";
}

/** Segundos que se facturan aparte, en SQL (misma regla que segundosAFacturar). */
function sqlAFacturar(string $alias = 'f'): string
{
    $fac = sqlFacturable(sqlSegundos($alias));
    return "(CASE $alias.tipo
              WHEN 'facturable' THEN $fac
              WHEN 'bono' THEN IF($alias.fin IS NULL, 0, GREATEST(0, $fac - " . sqlMinutosBono($alias) . ' * 60))
              ELSE 0 END)';
}

/** Condición: el fichaje tiene algo que se factura aparte. */
function sqlEsFacturable(string $alias = 'f'): string
{
    return "($alias.tipo = 'facturable' OR ($alias.tipo = 'bono' AND " . sqlAFacturar($alias) . ' > 0))';
}

/** Segundos que se facturan aparte. Necesita tipo, fin, segundos y min_bono. */
function segundosAFacturar(array $f): int
{
    return match ($f['tipo']) {
        'facturable' => segundosFacturables($f['segundos']),
        'bono'       => $f['fin'] === null ? 0 : max(0, segundosFacturables($f['segundos']) - (int) $f['min_bono'] * 60),
        default      => 0,
    };
}

/** Importe a facturar aparte (null si no hay nada que facturar o no tiene tarifa). */
function importeAFacturar(array $f): ?float
{
    $seg = segundosAFacturar($f);
    return $seg === 0 || $f['coste_hora'] === null ? null : $seg / 3600 * (float) $f['coste_hora'];
}

/** ¿Es un cliente laboral que aún no está en FileMaker? Su tiempo se cuenta, pero no se puede facturar. */
function faltaEnFm(int $clienteId): bool
{
    return fmActivo() && (bool) query('SELECT 1 FROM clientes WHERE id = :c AND personal_de IS NULL AND fm_id IS NULL', [':c' => $clienteId])->fetchColumn();
}

/** Deja pendiente de cerrar un fichaje terminado cuyo cliente aún no está en FileMaker. Devuelve si es el caso. */
function dejarPorCerrar(int $fichajeId): bool
{
    $f = findOwned('fichajes', $fichajeId);
    if (!$f || $f['personal'] || $f['facturado'] || $f['fin'] === null || !faltaEnFm((int) $f['cliente_id'])) {
        return false;
    }
    query('UPDATE fichajes SET por_cerrar = 1 WHERE id = :id', [':id' => $fichajeId]);
    return true;
}

/** ¿Se puede marcar como facturado desde un formulario? No si el cliente falta en FileMaker o está por cerrar. */
function puedeFacturarse(int $clienteId, bool $personal, ?array $f): bool
{
    return $personal || (!faltaEnFm($clienteId) && !($f && $f['por_cerrar']));
}

/** Marca o desmarca como facturado, solo si hay algo que facturar. Lo que espera a su cliente en FileMaker no se puede marcar. Devuelve si cambió. */
function marcarFacturado(int $fichajeId, bool $valor): bool
{
    [$guard, $gp] = writeGuard('f');
    $puede = $valor && fmActivo() ? ' AND (f.personal = 1 OR (f.por_cerrar = 0 AND EXISTS (SELECT 1 FROM clientes c WHERE c.id = f.cliente_id AND c.fm_id IS NOT NULL)))' : '';
    return query(
        'UPDATE fichajes f SET f.facturado = :v, f.facturado_en = IF(:v2 = 1, COALESCE(f.facturado_en, CURDATE()), NULL)
          WHERE f.id = :id AND ' . sqlEsFacturable('f') . "$puede $guard",
        [':v' => (int) $valor, ':v2' => (int) $valor, ':id' => $fichajeId] + $gp
    )->rowCount() > 0;
}

/** Destino de un fichaje (SQL), con las claves de DESTINOS_FICHAJE. Una garantía solo va a parte si se pidió al cerrarla. */
function sqlDestino(string $alias = 'f'): string
{
    return "(CASE WHEN $alias.personal = 1 THEN 'ninguno' WHEN $alias.tipo IN ('bono', 'tarifa_plana') THEN $alias.tipo
              WHEN $alias.tipo = 'garantia' AND COALESCE($alias.con_parte, 0) = 0 THEN 'ninguno' ELSE 'parte' END)";
}

// --- Tipo propuesto para cada cliente -----------------------------------------

/**
 * Tipo que corresponde a un cliente (SQL): bono si tiene alguno abierto, tarifa plana si la tiene
 * y, si no, facturable. Sin FileMaker manda antes el tipo habitual de su ficha.
 */
function sqlTipoSugerido(string $alias = 'c'): string
{
    $bono = "EXISTS (SELECT 1 FROM bonos bs WHERE bs.cliente_id = $alias.id AND bs.activo = 1 AND " . sqlBonoValido('bs') . ')';
    return fmActivo() ? "IF($bono, 'bono', IF($alias.fm_tarifa = 1, 'tarifa_plana', 'facturable'))"
        : "COALESCE($alias.tipo_habitual, IF($bono, 'bono', 'facturable'))";
}

/** Orden (SQL) del último bono al primero: por número en FileMaker y por fecha en los de la app. */
function sqlUltimoBono(string $alias = 'b'): string
{
    return "CAST($alias.codigo AS UNSIGNED) DESC, $alias.fecha DESC, $alias.id DESC";
}

/** Minutos libres en el último bono abierto del cliente (SQL). */
function sqlSaldoCliente(string $alias = 'c'): string
{
    return "COALESCE((SELECT b.minutos - b.minutos_previos - " . sqlConsumido('b') . "
                        FROM bonos b WHERE b.cliente_id = $alias.id AND b.activo = 1 AND " . sqlBonoValido('b') . '
                       ORDER BY ' . sqlUltimoBono('b') . ' LIMIT 1), 0)';
}

function sqlConsumido(string $alias = 'b'): string
{
    return "COALESCE((SELECT SUM(x.minutos) FROM bono_consumos x WHERE x.bono_id = $alias.id), 0)";
}

/** ['tipo', 'saldo' (min, del último bono), 'bonos' (activos), 'tarifa' (tiene tarifa plana en FileMaker)] de un cliente. */
function cobroCliente(int $clienteId): array
{
    $r = query(
        'SELECT ' . sqlTipoSugerido('c') . ' AS tipo, ' . sqlSaldoCliente('c') . ' AS saldo,
                (SELECT COUNT(*) FROM bonos n WHERE n.cliente_id = c.id AND n.activo = 1 AND ' . sqlBonoValido('n') . ') AS bonos, c.fm_tarifa
           FROM clientes c WHERE c.id = :c',
        [':c' => $clienteId]
    )->fetch();
    return ['tipo' => $r['tipo'] ?? 'facturable', 'saldo' => (int) ($r['saldo'] ?? 0), 'bonos' => (int) ($r['bonos'] ?? 0),
            'tarifa' => fmActivo() && ($r['fm_tarifa'] ?? 0)];
}

/** ¿Tiene bono y tarifa plana? Entonces hay que preguntar a cuál va. */
function tieneAmbos(array $cobro): bool
{
    return $cobro['bonos'] > 0 && $cobro['tarifa'];
}

/** Adónde va una intervención facturable del cliente: "Va a su bono: le quedan 3,5 h." */
function textoDestino(array $cobro): string
{
    return match (true) {
        tieneAmbos($cobro) => 'Tiene bono y tarifa plana: se elige al cerrar la intervención.',
        $cobro['tipo'] === 'bono' => 'Va a su bono: ' . ($cobro['saldo'] > 0 ? 'le quedan ' . horasMin($cobro['saldo']) . '.' : 'está agotado.'),
        $cobro['tipo'] === 'tarifa_plana' => 'Va a su tarifa plana.',
        default => fmActivo() ? 'No tiene bono ni tarifa plana: va como parte.' : '',
    };
}

/**
 * Tipo recibido por POST. Los formularios solo preguntan si es facturable o garantía: lo
 * facturable va al bono o a la tarifa plana del cliente, si tiene. Con $exacto (al corregir
 * un fichaje) se respeta el tipo elegido.
 */
function tipoPost(int $clienteId, bool $exacto = false): string
{
    $t = input('tipo');
    return $t === 'garantia' || ($exacto && isset(TIPOS_FICHAJE[$t])) ? $t : cobroCliente($clienteId)['tipo'];
}

/**
 * Valor de "facturado" al guardar un formulario. La casilla solo cuenta en los
 * facturables; en un bono se conserva el de su exceso, que se marca en el listado.
 */
function facturadoSegunTipo(string $tipo, bool $marcado, ?array $f): int
{
    return match ($tipo) {
        'facturable' => (int) $marcado,
        'bono'       => $f && $f['tipo'] === 'bono' ? (int) $f['facturado'] : 0,
        default      => 0,
    };
}

// --- Bonos ---------------------------------------------------------------------

function bono(int $id): ?array
{
    return query(
        'SELECT b.*, ' . sqlConsumido('b') . ' AS consumido, c.nombre AS cliente, a.id AS albaran_id, a.numero AS albaran,
                COALESCE(a.facturado, 0) AS albaran_facturado
           FROM bonos b
           JOIN clientes c ON c.id = b.cliente_id
      LEFT JOIN albaranes a ON a.bono_id = b.id
          WHERE b.id = :id',
        [':id' => $id]
    )->fetch() ?: null;
}

function saldoBono(array $b): int
{
    return (int) $b['minutos'] - (int) $b['minutos_previos'] - (int) $b['consumido'];
}

/** Bonos abiertos del cliente, el último primero. Las horas van siempre a ese. */
function bonosAbiertos(int $clienteId): array
{
    return query(
        'SELECT b.*, ' . sqlConsumido('b') . ' AS consumido FROM bonos b
          WHERE b.cliente_id = :c AND b.activo = 1 AND ' . sqlBonoValido('b') . ' ORDER BY ' . sqlUltimoBono('b'),
        [':c' => $clienteId]
    )->fetchAll();
}

/** Importe del último bono del cliente, para proponerlo en el siguiente. */
function importeUltimoBono(int $clienteId): ?string
{
    return query(
        'SELECT importe FROM bonos WHERE cliente_id = :c AND importe IS NOT NULL ORDER BY fecha DESC, id DESC LIMIT 1',
        [':c' => $clienteId]
    )->fetchColumn() ?: null;
}

/** Siguiente número de una serie: ALB-2026-0001. Llamar dentro de una transacción. */
function siguienteNumero(string $serie, string $fecha): string
{
    $clave = [':s' => $serie, ':a' => (int) substr($fecha, 0, 4)];
    query('INSERT INTO contadores (serie, anio, ultimo) VALUES (:s, :a, 1) ON DUPLICATE KEY UPDATE ultimo = ultimo + 1', $clave);
    $n = (int) query('SELECT ultimo FROM contadores WHERE serie = :s AND anio = :a', $clave)->fetchColumn();
    return sprintf('%s-%d-%04d', $serie, $clave[':a'], $n);
}

/** Crea un bono y, salvo que se indique, su albarán. Llamar dentro de una transacción. */
function crearBono(int $clienteId, string $fecha, ?float $importe, int $minutosPrevios = 0, bool $conAlbaran = true, ?string $notas = null): int
{
    if (fmActivo()) {
        throw new LogicException('Los bonos se crean en FileMaker.');
    }
    $codigo = siguienteNumero('BONO', $fecha);
    $minutos = (int) round(BONO_HORAS * 60);
    query(
        'INSERT INTO bonos (cliente_id, codigo, fecha, minutos, minutos_previos, importe, notas, creado_por)
         VALUES (:c, :co, :f, :m, :mp, :i, :n, :u)',
        [':c' => $clienteId, ':co' => $codigo, ':f' => $fecha, ':m' => $minutos, ':mp' => $minutosPrevios,
         ':i' => $importe, ':n' => $notas, ':u' => currentUserId()]
    );
    $id = (int) db()->lastInsertId();
    if ($conAlbaran) {
        query(
            'INSERT INTO albaranes (numero, cliente_id, bono_id, fecha, concepto, importe, creado_por)
             VALUES (:n, :c, :b, :f, :co, :i, :u)',
            [':n' => siguienteNumero('ALB', $fecha), ':c' => $clienteId, ':b' => $id, ':f' => $fecha,
             ':co' => 'Bono de ' . horasMin($minutos) . ' de asistencia técnica (' . $codigo . ')', ':i' => $importe, ':u' => currentUserId()]
        );
    }
    return $id;
}

/** Bonos de los que ha descontado un fichaje: [['codigo', 'minutos', 'bono_id'], ...] */
function consumosDeFichaje(int $fichajeId): array
{
    return query(
        'SELECT bc.id, bc.bono_id, bc.minutos, bc.anotado, b.codigo, b.cliente_id
           FROM bono_consumos bc JOIN bonos b ON b.id = bc.bono_id
          WHERE bc.fichaje_id = :f ORDER BY b.fecha, b.id',
        [':f' => $fichajeId]
    )->fetchAll();
}

/**
 * Ajusta lo que un fichaje descuenta de los bonos a su tipo, cliente y duración actuales.
 * Hay que llamarla después de crear, detener o modificar un fichaje. Solo mueve la
 * diferencia, así que repetirla no cambia nada. Devuelve los minutos que no caben.
 *  - En marcha: aún no se descuenta (y lo ya descontado se conserva si se reanudó).
 *  - $decision 'nuevo':  crea los bonos que falten, con albarán.
 *  - $decision 'aparte': lo que no quepa se facturará aparte.
 * Con FileMaker activo, antes se leen de allí los bonos; si no se puede, no se descuenta
 * nada nuevo, y los bonos que falten se crean allí (crearBonoFm).
 * Se gasta siempre el último bono abierto. De uno anterior solo se conserva lo que este
 * fichaje haya usado para completarlo (se acabó y el resto pasó al nuevo).
 */
function repartirEnBonos(int $fichajeId, string $decision = '', ?float $importeBono = null): int
{
    if (fichajeAnotado($fichajeId)) {
        return 0;
    }
    prepararLineaTarifa($fichajeId);
    $leido = true;
    if (fmActivo()) {
        $previo = query("SELECT cliente_id FROM fichajes WHERE id = :f AND tipo = 'bono' AND fin IS NOT NULL", [':f' => $fichajeId])->fetchColumn();
        $leido = !$previo || sincronizarBonos((int) $previo) === null;
    }
    return enTransaccion(function () use ($fichajeId, $decision, $importeBono, $leido): int {
        // Bloquear al cliente evita que dos técnicos gasten a la vez las mismas horas
        query('SELECT c.id FROM clientes c JOIN fichajes f ON f.cliente_id = c.id WHERE f.id = :f FOR UPDATE', [':f' => $fichajeId]);
        $f = query('SELECT * FROM fichajes WHERE id = :f FOR UPDATE', [':f' => $fichajeId])->fetch();
        $cid = (int) $f['cliente_id'];
        $necesita = $f['tipo'] === 'bono' && $f['fin'] !== null
            ? intdiv(segundosFacturables(strtotime($f['fin']) - strtotime($f['inicio'])), 60) : 0;

        $decidido = $f['facturado'] || ($f['exceso_aparte'] && $decision === '');
        $ultimo = (int) (bonosAbiertos($cid)[0]['id'] ?? 0);
        $tiene = 0;
        $consumos = [];
        foreach (consumosDeFichaje($fichajeId) as $c) {
            if ($f['tipo'] !== 'bono' || (int) $c['cliente_id'] !== $cid || (!$decidido && $leido && pasaAlUltimo($c, $ultimo))) {
                query('DELETE FROM bono_consumos WHERE id = :id', [':id' => $c['id']]);
            } else {
                $consumos[] = $c;
                $tiene += (int) $c['minutos'];
            }
        }
        if ($f['tipo'] !== 'bono' || $f['fin'] === null) {
            return 0;
        }

        // Dura menos que antes: se devuelven horas, primero al bono más reciente
        foreach (array_reverse($consumos) as $c) {
            $quitar = min($tiene - $necesita, (int) $c['minutos']);
            if ($quitar <= 0) {
                break;
            }
            $quitar === (int) $c['minutos']
                ? query('DELETE FROM bono_consumos WHERE id = :id', [':id' => $c['id']])
                : query('UPDATE bono_consumos SET minutos = minutos - :m WHERE id = :id', [':m' => $quitar, ':id' => $c['id']]);
            $tiene -= $quitar;
        }

        // En FileMaker se han gastado mientras tanto horas de ese bono: se suelta lo que ya no cabe
        foreach (fmActivo() ? consumosDeFichaje($fichajeId) : [] as $c) {
            $quitar = min(-saldoBono(bono((int) $c['bono_id'])), (int) $c['minutos']);
            if ($quitar > 0) {
                query('UPDATE bono_consumos SET minutos = minutos - :m WHERE id = :id', [':m' => $quitar, ':id' => $c['id']]);
                query('DELETE FROM bono_consumos WHERE id = :id AND minutos = 0', [':id' => $c['id']]);
                $tiene -= $quitar;
            }
        }

        if (!$decidido && $leido) {
            $tiene += consumirDeBonos($fichajeId, $cid, $necesita - $tiene);
            while ($decision === 'nuevo' && !fmActivo() && $tiene < $necesita) {
                crearBono($cid, date('Y-m-d'), $importeBono);
                $tiene += consumirDeBonos($fichajeId, $cid, $necesita - $tiene);
            }
        }
        $falta = $necesita - $tiene;
        $aparte = $falta > 0 && ($f['exceso_aparte'] && $decision === '' || $decision === 'aparte');
        query('UPDATE fichajes SET exceso_aparte = :e WHERE id = :f', [':e' => (int) $aparte, ':f' => $fichajeId]);
        return $falta;
    });
}

/** ¿Esas horas están en un bono anterior sin haberlo completado? Entonces van al último. */
function pasaAlUltimo(array $consumo, int $ultimo): bool
{
    return $ultimo > 0 && (int) $consumo['bono_id'] !== $ultimo && saldoBono(bono((int) $consumo['bono_id'])) > 0;
}

/** Descuenta hasta $minutos del último bono abierto. Devuelve los que caben. */
function consumirDeBonos(int $fichajeId, int $clienteId, int $minutos): int
{
    $b = bonosAbiertos($clienteId)[0] ?? null;
    $m = $b ? min($minutos, saldoBono($b)) : 0;
    if ($m <= 0) {
        return 0;
    }
    query(
        'INSERT INTO bono_consumos (bono_id, fichaje_id, minutos) VALUES (:b, :f, :m)
         ON DUPLICATE KEY UPDATE minutos = minutos + VALUES(minutos)',
        [':b' => $b['id'], ':f' => $fichajeId, ':m' => $m]
    );
    return $m;
}

/**
 * Qué pasaría al cobrar este fichaje con bono, sin guardar nada:
 * ['necesita', 'cubierto', 'falta', 'nuevos' (bonos a crear), 'horas' (de cada uno), 'reparto' => [['codigo', 'minutos', 'saldo']],
 *  'otros' (bonos anteriores abiertos con horas, que no se usan)]
 */
function previsionBono(array $f): array
{
    $horas = fmEscribe() ? horasBonoNuevo((int) $f['cliente_id'], (int) $f['id']) : BONO_HORAS;
    $necesita = intdiv(segundosFacturables(strtotime($f['fin']) - strtotime($f['inicio'])), 60);
    $abiertos = bonosAbiertos((int) $f['cliente_id']);
    $ultimo = (int) ($abiertos[0]['id'] ?? 0);
    $reparto = [];
    foreach (consumosDeFichaje((int) $f['id']) as $c) {
        if ((int) $c['cliente_id'] === (int) $f['cliente_id'] && ($f['facturado'] || !pasaAlUltimo($c, $ultimo))) {
            $reparto[(int) $c['bono_id']] = ['codigo' => $c['codigo'], 'minutos' => (int) $c['minutos'], 'saldo' => (int) $c['minutos']];
        }
    }
    $cubierto = array_sum(array_column($reparto, 'minutos'));
    if ($abiertos && saldoBono($b = $abiertos[0]) > 0) {
        $m = max(0, min($necesita - $cubierto, saldoBono($b)));
        $r = $reparto[(int) $b['id']] ?? ['codigo' => $b['codigo'], 'minutos' => 0, 'saldo' => 0];
        $reparto[(int) $b['id']] = ['codigo' => $b['codigo'], 'minutos' => $r['minutos'] + $m, 'saldo' => $r['saldo'] + saldoBono($b)];
        $cubierto += $m;
    }
    $falta = max(0, $necesita - $cubierto);
    return [
        'necesita' => $necesita,
        'cubierto' => $cubierto,
        'falta'    => $falta,
        'nuevos'   => (int) ceil($falta / ($horas * 60)),
        'horas'    => $horas,
        'reparto'  => array_values(array_filter($reparto, fn ($r) => $r['minutos'] > 0)),
        'otros'    => array_filter(array_slice($abiertos, 1), fn ($b) => saldoBono($b) > 0),
    ];
}

function albaran(int $id): ?array
{
    return query(
        'SELECT a.*, c.nombre AS cliente, c.nif, c.email, c.telefono, b.codigo, b.minutos
           FROM albaranes a
           JOIN clientes c ON c.id = a.cliente_id
      LEFT JOIN bonos b ON b.id = a.bono_id
          WHERE a.id = :id',
        [':id' => $id]
    )->fetch() ?: null;
}

/** Etiqueta de cobro de un fichaje en los listados. */
function badgeTipo(string $tipo): string
{
    $clase = ['garantia' => 'badge-garantia', 'tarifa_plana' => 'badge-plana', 'bono' => 'badge-primary'][$tipo] ?? '';
    return '<span class="badge ' . $clase . '">' . e(TIPOS_FICHAJE[$tipo] ?? $tipo) . '</span>';
}

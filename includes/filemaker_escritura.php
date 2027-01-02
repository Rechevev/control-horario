<?php
declare(strict_types=1);

/**
 * =============================================================================
 *  LO QUE LA APP ESCRIBE EN FILEMAKER
 * =============================================================================
 *  Líneas de bono y de tarifa plana, bonos nuevos y su albarán. Apagado por
 *  defecto: en las copias se enciende con modo_pruebas.php y en los archivos
 *  reales, con escritura_real.php (ver fmEscribe()).
 *
 *  Por la Data API no se activan los guiones que FileMaker lanza al escribir a mano
 *  en una presentación. Por eso la app pone también horasTotales (la suma de las
 *  líneas) y cierra el bono al llegar a su límite, en la misma petición que la línea.
 *
 *  Si la conexión se corta a mitad no se sabe si FileMaker llegó a guardar. Nada se
 *  repite a ciegas: antes de volver a escribir se mira si la línea, el bono o el
 *  albarán ya están allí.
 *
 *  Las funciones fm...() de la primera parte no usan MySQL: son las mismas que
 *  ejecuta scripts/filemaker/probar_escritura.php.
 * =============================================================================
 */

const FM_DESTINOS = [
    'bono'   => ['archivo' => 'bonos', 'presentacion' => 'BonosDeClientes', 'portal' => 'bono_lineasBONO', 'total' => 'horasTotales'],
    'tarifa' => ['archivo' => 'tarifasplanas', 'presentacion' => 'TarifasPlanas', 'portal' => 'TarifaPlana_Lineas', 'total' => 'HorasTotales'],
];
const FM_TARIFA_LINEAS = 'Tabla Lineas';           // archivo tarifasplanas: todas las líneas
const FM_ACTUACIONES = ['Software', 'Hardware', 'Copias de seguridad', 'Mantenimiento', 'Proyecto'];
const FM_LIMITES = [10, 20, 30, 40, 50];            // horas para las que hay producto (Bono10…Bono50)
const FM_HORAS_TARIFA = 10;                         // el único con precio de tarifa; el de los demás se negocia
const FM_PORTAL_ALBARAN = 'albaranes_DetalleALBARANES';
const FM_GUION_ALBARAN = 'App_LineaAlbaran';        // archivo albaran: producto, unidades y concepto
const FM_PARTES_PRESENTACION = 'Partes_AppleSAT';
const FM_SEDE = 'SADAR';
/** TipoAsistencia de cada lugar (claves de LUGARES_PARTE), escrito como en los partes de FileMaker. */
const FM_ASISTENCIA = ['remoto' => 'CONTROL REMOTO', 'taller' => 'Laboratorio', 'domicilio' => 'ASISTENCIA EN DOMICILIO'];

// --- FileMaker, sin MySQL ------------------------------------------------------

/** Suma de las horas de las líneas de un registro. */
function fmSumaLineas(array $registro, string $portal): float
{
    return array_sum(array_map(fn ($l) => FileMaker::numero($l["$portal::HoraTrabajo"]) ?? 0, $registro['portalData'][$portal] ?? []));
}

/** recordId de la última línea de un registro (0 si no tiene). */
function fmUltimaLinea(array $registro, string $portal): int
{
    return max([0, ...array_map('intval', array_column($registro['portalData'][$portal] ?? [], 'recordId'))]);
}

/**
 * Nombre con el que aparece un técnico en las líneas de tarifa plana (FirmaTecnico): el más usado con
 * su id en las últimas 300. Si aún no tiene ninguna, $nombre en mayúsculas, como se escribe allí.
 */
function fmFirmaTecnico(FileMaker $tarifas, string $id, string $nombre): string
{
    $veces = [];
    foreach ($tarifas->registros(FM_TARIFA_LINEAS, null, max(1, $tarifas->total(FM_TARIFA_LINEAS) - 299)) as $l) {
        $firma = trim((string) ($l['fieldData']['FirmaTecnico'] ?? ''));
        if ($firma !== '' && trim((string) ($l['fieldData']['id_Tecnico'] ?? '')) === $id) {
            $veces[$firma] = ($veces[$firma] ?? 0) + 1;
        }
    }
    arsort($veces);
    return (string) (array_key_first($veces) ?? mb_strtoupper(trim($nombre)));
}

/**
 * Añade una línea y pone al día el total y el estado. Si se cortó un intento anterior,
 * $ultimaAntes es la última línea que había entonces: si la nueva ya está, no se repite.
 * $avisar(int) recibe la última línea justo antes de escribir.
 * $d: fecha (AAAA-MM-DD), horas, tecnico (id), nombre (del técnico), descripcion y tipo (solo tarifas).
 * La pantalla de tarifas enseña FirmaTecnico, no id_Tecnico; en los bonos ese campo no se usa.
 * Error con código 0: no se sabe si se escribió. Con otro código: seguro que no.
 */
function fmEscribirLinea(FileMaker $fm, string $destino, int $registro, array $d, ?int $ultimaAntes = null, ?callable $avisar = null): void
{
    ['presentacion' => $p, 'portal' => $portal, 'total' => $total] = FM_DESTINOS[$destino];
    $r = $fm->registro($p, $registro, $portal);
    foreach ($ultimaAntes === null ? [] : $r['portalData'][$portal] ?? [] as $l) {
        if ((int) $l['recordId'] > $ultimaAntes && FileMaker::fecha($l["$portal::FechaTrabajo"]) === $d['fecha']
            && FileMaker::numero($l["$portal::HoraTrabajo"]) === round($d['horas'], 2) && trim((string) $l["$portal::id_Tecnico"]) === $d['tecnico']) {
            return;
        }
    }
    $suma = round(fmSumaLineas($r, $portal) + $d['horas'], 2);
    $campos = [$total => $suma];
    if ($destino === 'bono') {
        $limite = FileMaker::numero($r['fieldData']['LimiteHorasBono']) ?? 0;
        if ((int) FileMaker::numero($r['fieldData']['isEstadoBono']) !== 1 || $suma > $limite + 0.001) {
            throw new FileMakerError('El bono ha cambiado en FileMaker y estas horas ya no caben.', -1);
        }
        $campos += $suma > $limite - 0.001 ? ['isEstadoBono' => 0] : [];
    } elseif ((int) FileMaker::numero($r['fieldData']['isEstadoTarifa']) !== 1) {
        throw new FileMakerError('La tarifa plana se ha cerrado en FileMaker.', -1);
    }
    $propios = $destino === 'tarifa'
        ? ["$portal::TipoActuacion" => $d['tipo'], "$portal::FirmaTecnico" => fmFirmaTecnico($fm, $d['tecnico'], $d['nombre'])] : [];
    $avisar && $avisar(fmUltimaLinea($r, $portal));
    $fm->editar($p, $registro, $campos, $portal, [
        "$portal::FechaTrabajo" => date('m/d/Y', strtotime($d['fecha'])),
        "$portal::HoraTrabajo"  => round($d['horas'], 2),
        "$portal::Descripcion"  => $d['descripcion'],
        "$portal::id_Tecnico"   => $d['tecnico'],
    ] + $propios, (string) ($r['modId'] ?? ''));
}

/** Crea un bono (el número lo pone FileMaker). Devuelve su recordId. */
function fmCrearBono(FileMaker $bonos, int $fmCliente, int $horas): int
{
    return $bonos->crear('BonosDeClientes', ['id_Cliente' => $fmCliente, 'LimiteHorasBono' => $horas]);
}

/**
 * Hace lo que el botón CREAR ALBARÁN para un bono: albarán con su línea, enlazado con él.
 * Se puede repetir: si el bono ya tiene albarán, usa ese. Devuelve los campos del
 * albarán y 'cuadra': si su importe es correcto.
 */
function fmCrearAlbaran(FileMaker $bonos, FileMaker $albaran, int $registroBono, string $tecnico): array
{
    $b = $bonos->registro('BonosDeClientes', $registroBono)['fieldData'];
    $numero = (int) $b['numeroBono'];
    $cliente = (int) $b['id_Cliente'];
    if ($numero <= 0 || $cliente <= 0) {
        throw new FileMakerError('El bono no tiene número o cliente en FileMaker.', -1);
    }
    $hay = array_filter($albaran->buscar('Albaranes', ['id_Bono' => "==$numero"]), fn ($a) => (int) $a['fieldData']['id_Cliente'] === $cliente);
    $id = $hay ? (int) reset($hay)['recordId']
        : $albaran->crear('Albaranes', ['id_Cliente' => $cliente, 'LimiteHorasBono' => FileMaker::numero($b['LimiteHorasBono']), 'id_Bono' => $numero]);
    // El guion escribe en la primera línea del albarán, así que repetirlo no añade otra
    // FileMaker calcula base, IVA y total al guardar el albarán con la línea ya puesta: la primera
    // vez la línea aún no está y quedan a 0. Se vuelve a guardar hasta que cuadran con ella
    for ($i = 0, $bien = false; $i < 3 && !$bien; $i++) {
        $albaran->editar('Albaranes', $id, ['id_Tecnico' => $tecnico], guion: FM_GUION_ALBARAN);
        $r = $albaran->registro('Albaranes', $id, FM_PORTAL_ALBARAN);
        $bien = fmAlbaranCuadra($r);
    }
    $bonos->editar('BonosDeClientes', $registroBono, ['id_Albaran' => (string) $r['fieldData']['id']]);
    return $r['fieldData'] + ['cuadra' => $bien];
}

/** ¿El total del albarán es mayor que 0 y su base es la suma de sus líneas? */
function fmAlbaranCuadra(array $registro): bool
{
    $a = $registro['fieldData'];
    $base = (FileMaker::numero($a['baseImponible_IVA_21']) ?? 0) + (FileMaker::numero($a['baseImponible_IVA_0']) ?? 0);
    $lineas = array_sum(array_map(fn ($l) => FileMaker::numero($l[FM_PORTAL_ALBARAN . '::PrecioDeCoste_x_Unidades'] ?? '') ?? 0, $registro['portalData'][FM_PORTAL_ALBARAN] ?? []));
    return $base > 0 && abs($base - $lineas) < 0.01 && (FileMaker::numero($a['Importe_TOTAL']) ?? 0) >= $base;
}

/**
 * Crea un parte ya cerrado. Devuelve su recordId. Si se cortó un intento anterior, $ultimoAntes es el
 * último parte que había entonces para ese cliente: si hay uno posterior con la misma fecha, horas,
 * técnico, tipo y garantía, es ese y no se repite. Los textos no se comparan: FileMaker los puede cambiar
 * al guardarlos. $ajenos: recordId de partes que ya se sabe que son de otra intervención.
 * $avisar(int) recibe ese último parte justo antes de escribir.
 * $d: cliente (su número), fecha y cierre (AAAA-MM-DD), horas, tecnico, motivo, trabajo, asistencia, sede,
 * garantia (bool: precio 0 y ya facturado), precio (por hora; null = el que ponga FileMaker) y
 * salida (precio de la salida a domicilio; null = no hay salida. En garantía se pone a 0).
 */
function fmCrearParte(FileMaker $partes, array $d, ?int $ultimoAntes = null, ?callable $avisar = null, array $ajenos = []): int
{
    $hay = $partes->buscar(FM_PARTES_PRESENTACION, ['_FK_IDCliente' => "=={$d['cliente']}"], '_PK_IDParte');      // los últimos
    foreach ($ultimoAntes === null ? [] : $hay as $p) {
        $c = $p['fieldData'];
        if ((int) $p['recordId'] > $ultimoAntes && !in_array((int) $p['recordId'], $ajenos, true) && FileMaker::fecha($c['fechaRecepcion']) === $d['fecha']
            && FileMaker::numero($c['Horas']) === round($d['horas'], 2) && trim((string) $c['idTecnico']) === $d['tecnico']
            && mb_strtolower(trim((string) $c['TipoAsistencia'])) === mb_strtolower($d['asistencia'])
            && (mb_strtolower(trim((string) $c['Garantia'])) === 'si') === $d['garantia']) {
            return (int) $p['recordId'];
        }
    }
    $avisar && $avisar(max([0, ...array_map('intval', array_column($hay, 'recordId'))]));
    $precio = $d['garantia'] ? 0 : $d['precio'];
    return $partes->crear(FM_PARTES_PRESENTACION, [
        '_FK_IDCliente'    => $d['cliente'],
        'fechaRecepcion'   => date('m/d/Y', strtotime($d['fecha'])),
        'FechaCierre'      => date('m/d/Y', strtotime($d['cierre'])),
        'TipoAsistencia'   => $d['asistencia'],
        'Sede'             => $d['sede'],
        'idTecnico'        => $d['tecnico'],
        'Diagnostico'      => $d['motivo'],
        'TrabajoEfectuado' => $d['trabajo'],
        'Horas'            => round($d['horas'], 2),
        'Garantia'         => $d['garantia'] ? 'SI' : 'NO',
        'isFacturado'      => $d['garantia'] ? 'SI' : 'No',
    ] + ($precio === null ? [] : ['PrecioXHora' => $precio])
      + ($d['salida'] === null ? [] : ['numeroSalidasTaller' => 1, 'SalidaTaller' => $d['garantia'] ? 0 : $d['salida']]));
}

/** ¿El importe de un parte sin piezas es el que toca? En garantía, 0; si no, horas por precio más la salida. */
function fmParteCuadra(array $registro, bool $garantia): bool
{
    $c = $registro['fieldData'];
    $base = $garantia ? 0 : (FileMaker::numero($c['Horas']) ?? 0) * (FileMaker::numero($c['PrecioXHora']) ?? 0)
        + (FileMaker::numero($c['numeroSalidasTaller'] ?? '') ?? 0) * (FileMaker::numero($c['SalidaTaller'] ?? '') ?? 0);
    return ($garantia || $base > 0) && abs((FileMaker::numero($c['ImporteTotal_SinIVA']) ?? 0) - $base) < 0.01
        && (FileMaker::numero($c['ImporteTotal_ConIVA']) ?? 0) >= $base && (!$garantia || !FileMaker::numero($c['ImporteTotal_ConIVA']));
}

// --- Aplicación ----------------------------------------------------------------

/** ¿Está la app en modo de pruebas (scripts/filemaker/modo_pruebas.php)? */
function fmPruebas(): bool
{
    return defined('FM_SUFIJO') && FM_SUFIJO !== '';
}

/**
 * ¿Escribe la app en FileMaker? En las copias, con FM_ESCRIBIR y una base de datos MySQL aparte; en los
 * archivos reales, con FM_ESCRIBIR_REAL y la base de datos real. Los números de registro de la copia y del
 * original coinciden, así que nunca se mezclan: con cualquier otra combinación no se escribe.
 */
function fmEscribe(): bool
{
    if (!fmActivo()) {
        return false;
    }
    return fmPruebas()
        ? defined('FM_ESCRIBIR') && FM_ESCRIBIR === true && FM_SUFIJO === '_pruebas' && str_ends_with(DB_NAME, '_pruebas')
        : defined('FM_ESCRIBIR_REAL') && FM_ESCRIBIR_REAL === true && !str_ends_with(DB_NAME, '_pruebas');
}

/** Id de FileMaker del técnico de un usuario, o null si aún no se ha indicado. */
function fmTecnico(int $usuarioId): ?string
{
    return query('SELECT fm_tecnico FROM usuarios WHERE id = :u', [':u' => $usuarioId])->fetchColumn() ?: null;
}

/** Comprueba un id de técnico para un usuario (0 = nuevo). Devuelve el error o null. Vacío vale. */
function validarTecnico(string $id, int $usuarioId): ?string
{
    if (!preg_match('/^(E\d{1,4})?$/', $id)) {
        return 'Escribe el id tal como está en FileMaker, por ejemplo E4.';
    }
    $otro = $id === '' ? false : query('SELECT nombre FROM usuarios WHERE fm_tecnico = :t AND id <> :u LIMIT 1', [':t' => $id, ':u' => $usuarioId])->fetchColumn();
    return $otro === false ? null : "El id $id ya es de $otro.";
}

/** Mensaje de un error al escribir. */
function fmTextoError(FileMakerError $ex): string
{
    error_log('FileMaker: ' . $ex->getMessage());
    return $ex->getCode() !== 0 ? $ex->getMessage()
        : 'Se ha cortado la conexión con FileMaker y no se sabe si ha llegado a guardarse. Vuelve a intentarlo: antes se comprueba allí, así que no se duplica.';
}

/** Ejecuta $fn sin que otra petición escriba a la vez para ese cliente. */
function fmConBloqueo(int $clienteId, callable $fn): ?string
{
    $clave = 'fm_' . DB_NAME . "_$clienteId";
    if (!query('SELECT GET_LOCK(:k, 15)', [':k' => $clave])->fetchColumn()) {
        return 'Otro técnico está anotando horas de este cliente. Vuelve a intentarlo en unos segundos.';
    }
    try {
        return $fn();
    } finally {
        query('SELECT RELEASE_LOCK(:k)', [':k' => $clave]);
    }
}

/** Un fichaje de tarifa plana terminado queda con su línea por anotar; si deja de serlo, se quita (salvo que espere su parte). */
function prepararLineaTarifa(int $fichajeId): void
{
    if (!fmEscribe()) {
        return;
    }
    if (query("SELECT 1 FROM fichajes WHERE id = :f AND tipo = 'tarifa_plana' AND fin IS NOT NULL", [':f' => $fichajeId])->fetchColumn()) {
        query('INSERT IGNORE INTO fm_lineas (fichaje_id, bono_id) VALUES (:f, 0)', [':f' => $fichajeId]);
    } else {
        query("DELETE l FROM fm_lineas l JOIN fichajes f ON f.id = l.fichaje_id
                WHERE l.fichaje_id = :f AND l.bono_id = 0 AND l.estado = 'pendiente' AND NOT (" . sqlDestino('f') . " = 'parte' AND f.lugar IS NOT NULL)", [':f' => $fichajeId]);
    }
}

/** Al cerrar un fichaje que va a un parte: queda pendiente de crearlo. Lo llama solo el cierre, así los antiguos no cuentan. */
function prepararParte(int $fichajeId): void
{
    // Si otra ventana lo acaba de crear o enviar, no se toca
    query("UPDATE fm_lineas SET fm_registro = NULL, numero = NULL, tipo_actuacion = NULL WHERE fichaje_id = :f AND bono_id = 0 AND estado = 'pendiente'", [':f' => $fichajeId]);
    query('INSERT IGNORE INTO fm_lineas (fichaje_id, bono_id) VALUES (:f, 0)', [':f' => $fichajeId]);
}

/** Texto que se escribe en FileMaker como trabajo de un fichaje. */
function fmDescripcion(array $f): string
{
    return trim(implode("\n", array_filter([$f['proyecto'], $f['descripcion']]))) ?: 'Asistencia técnica';
}

/**
 * Crea en FileMaker el parte de un fichaje, si lo tiene pendiente, y lo enlaza. Avisa con flash() de su
 * número e importe. Devuelve null o el motivo si no se ha podido. Hay que llamarla con el cliente bloqueado.
 */
function crearParteFm(array $f): ?string
{
    $clave = [':f' => $f['id']];
    $l = query('SELECT *, actualizado_en > NOW() - INTERVAL 1 MINUTE AS reciente FROM fm_lineas WHERE fichaje_id = :f AND bono_id = 0', $clave)->fetch();
    if (!$l || $l['estado'] === 'hecha') {
        return null;
    }
    if ($f['lugar'] === null) {
        return 'Falta indicar dónde ha sido la intervención.';
    }
    $segundos = segundosFacturables(strtotime($f['fin']) - strtotime($f['inicio']));
    if ($segundos <= 0) {
        return 'La intervención no llega a contar tiempo. Corrige sus horas antes de crear el parte.';
    }
    $garantia = $f['tipo'] === 'garantia';
    $reintento = $l['estado'] === 'enviando';
    $partes = null;
    try {
        $fmId = fmIdCliente((int) $f['cliente_id']);
        if ($fmId === null) {
            return 'Este cliente no está vinculado con FileMaker. Un administrador puede indicar su número en la ficha del cliente.';
        }
        // Partes que ya son de otra intervención: un reintento no debe tomarlos por el suyo
        $ajenos = array_map('intval', query(
            "SELECT l.fm_registro FROM fm_lineas l JOIN fichajes f ON f.id = l.fichaje_id
              WHERE l.bono_id = 0 AND l.fichaje_id <> :f AND l.fm_registro IS NOT NULL AND f.tipo IN ('facturable', 'garantia')",
            $clave
        )->fetchAll(PDO::FETCH_COLUMN));
        $partes = fmAbrir('partes');
        $creado = false;
        try {
            $id = fmCrearParte($partes, [
                'cliente'    => $fmId,
                'fecha'      => substr($f['inicio'], 0, 10),
                'cierre'     => substr($f['fin'], 0, 10),
                'horas'      => $segundos / 3600,
                'tecnico'    => $f['fm_tecnico'],
                'motivo'     => (string) $f['motivo'],
                'trabajo'    => fmDescripcion($f),
                'asistencia' => FM_ASISTENCIA[$f['lugar']],
                'sede'       => FM_SEDE,
                'garantia'   => $garantia,
                'precio'     => $f['coste_hora'] === null ? null : (float) $f['coste_hora'],
                'salida'     => $f['salida'] === null ? null : (float) $f['salida'],
            ], $reintento ? (int) $l['ultima_linea'] : null, function (int $ultimo) use ($clave, &$creado, $reintento, $l): void {
                if ($reintento && $l['reciente']) {       // el envío cortado aún podría estar en camino
                    throw new FileMakerError('El parte no aparece todavía en FileMaker. Espera un minuto y vuelve a intentarlo, para no crearlo dos veces.', -1);
                }
                query("UPDATE fm_lineas SET estado = 'enviando', ultima_linea = :u WHERE fichaje_id = :f AND bono_id = 0", $clave + [':u' => $ultimo]);
                $creado = true;
            }, $ajenos);
        } catch (FileMakerError $ex) {
            // Rechazado al crearlo: seguro que no está. Si ha fallado antes, al leer, el estado anterior sigue valiendo
            if ($creado && $ex->getCode() !== 0) {
                query("UPDATE fm_lineas SET estado = 'pendiente' WHERE fichaje_id = :f AND bono_id = 0", $clave);
            }
            throw $ex;
        }
        query("UPDATE fm_lineas SET estado = 'hecha', fm_registro = :r WHERE fichaje_id = :f AND bono_id = 0", $clave + [':r' => $id]);
    } catch (FileMakerError $ex) {
        fmCerrar(array_filter([$partes]));
        return fmTextoError($ex);
    }
    // El parte ya está: lo que falle desde aquí no obliga a repetirlo
    try {
        $r = $partes->registro(FM_PARTES_PRESENTACION, $id);
        $c = $r['fieldData'];
        $numero = trim((string) $c['_PK_IDParte']);
        query('UPDATE fm_lineas SET numero = :n WHERE fichaje_id = :f AND bono_id = 0', $clave + [':n' => $numero]);
        if (!$garantia) {       // el precio por hora que ha puesto FileMaker, si no se indicó otro
            query('UPDATE fichajes SET coste_hora = COALESCE(coste_hora, :p) WHERE id = :f', $clave + [':p' => FileMaker::numero($c['PrecioXHora'])]);
        }
        if (!$creado) {
            flash('warning', "El intento anterior sí llegó a FileMaker: se ha enlazado el parte $numero, sin crear otro. Comprueba allí que es el de esta intervención.");
        }
        $texto = ($creado ? 'Creado el parte' : 'Parte') . " $numero en FileMaker";
        fmParteCuadra($r, $garantia)
            ? flash('success', "$texto: " . dinero(FileMaker::numero($c['ImporteTotal_ConIVA']) ?? 0) . ($garantia ? ', en garantía.' : ', IVA incluido.'))
            : flash('danger', "$texto, pero su importe no cuadra con las horas y la salida. Corrígelo allí antes de facturarlo.");
    } catch (FileMakerError $ex) {
        error_log('FileMaker: ' . $ex->getMessage());
        flash('warning', 'El parte está creado en FileMaker, pero no se ha podido leer su número ni comprobar su importe. Míralo allí.');
    } finally {
        fmCerrar([$partes]);
    }
    return null;
}

/** Condición SQL: al fichaje le faltan horas por anotar en FileMaker. */
function sqlPorAnotar(string $alias = 'f'): string
{
    return "($alias.fin IS NOT NULL AND (EXISTS (SELECT 1 FROM bono_consumos pa WHERE pa.fichaje_id = $alias.id AND pa.anotado = 0)
              OR EXISTS (SELECT 1 FROM fm_lineas pl WHERE pl.fichaje_id = $alias.id AND pl.estado <> 'hecha')))";
}

/** Lo que un fichaje tiene o debe tener en FileMaker: [['bono_id', 'numero', 'minutos', 'estado', 'fm_registro', ...], ...] */
function lineasFm(int $fichajeId): array
{
    return query(
        "SELECT bc.bono_id, b.codigo AS numero, bc.minutos, IF(bc.anotado = 1, 'hecha', COALESCE(l.estado, 'pendiente')) AS estado,
                b.fm_id AS fm_registro, NULL AS tipo_actuacion, l.ultima_linea
           FROM bono_consumos bc
           JOIN bonos b ON b.id = bc.bono_id AND b.fm_id IS NOT NULL
      LEFT JOIN fm_lineas l ON l.fichaje_id = bc.fichaje_id AND l.bono_id = bc.bono_id
          WHERE bc.fichaje_id = :f
          UNION ALL
         SELECT 0, numero, minutos, estado, fm_registro, tipo_actuacion, ultima_linea FROM fm_lineas WHERE fichaje_id = :f2 AND bono_id = 0
          ORDER BY bono_id",
        [':f' => $fichajeId, ':f2' => $fichajeId]
    )->fetchAll();
}

/** Escribe en FileMaker las líneas o el parte que falten de un fichaje. Devuelve null si está todo o el motivo si no. */
function anotarEnFm(int $fichajeId): ?string
{
    $f = query(
        'SELECT f.*, u.nombre AS tecnico, u.fm_tecnico, p.nombre AS proyecto FROM fichajes f
           JOIN usuarios u ON u.id = f.usuario_id LEFT JOIN proyectos p ON p.id = f.proyecto_id WHERE f.id = :f',
        [':f' => $fichajeId]
    )->fetch();
    if (!$f || !fmEscribe() || $f['fin'] === null) {
        return null;
    }
    if (!$f['fm_tecnico']) {
        return "Falta el id de técnico de {$f['tecnico']} en FileMaker. Se indica en Mi perfil o en su ficha de usuario.";
    }
    $cid = (int) $f['cliente_id'];
    $error = fmConBloqueo($cid, function () use ($fichajeId, $f): ?string {
        if (!in_array($f['tipo'], ['bono', 'tarifa_plana'], true)) {
            return crearParteFm($f);
        }
        $abiertos = [];
        try {
            foreach (lineasFm($fichajeId) as $l) {
                if ($l['estado'] === 'hecha') {
                    continue;
                }
                $destino = $l['bono_id'] ? 'bono' : 'tarifa';
                if (!$l['fm_registro']) {
                    return 'Elige en qué tarifa plana se anota.';
                }
                // Lo que se intentó escribir no cambia aunque el fichaje se haya tocado después
                $minutos = $l['bono_id'] || $l['estado'] === 'enviando' ? (int) $l['minutos']
                    : intdiv(segundosFacturables(strtotime($f['fin']) - strtotime($f['inicio'])), 60);
                $clave = [':f' => $fichajeId, ':b' => $l['bono_id']];
                try {
                    fmEscribirLinea($abiertos[$destino] ??= fmAbrir(FM_DESTINOS[$destino]['archivo']), $destino, (int) $l['fm_registro'], [
                        'fecha'       => substr($f['inicio'], 0, 10),
                        'horas'       => $minutos / 60,
                        'tecnico'     => $f['fm_tecnico'],
                        'nombre'      => $f['tecnico'],
                        'descripcion' => fmDescripcion($f),
                        'tipo'        => $l['tipo_actuacion'],
                    ], $l['estado'] === 'enviando' ? (int) $l['ultima_linea'] : null, fn (int $ultima) => query(
                        "INSERT INTO fm_lineas (fichaje_id, bono_id, fm_registro, numero, minutos, ultima_linea, estado) VALUES (:f, :b, :r, :n, :m, :u, 'enviando')
                         ON DUPLICATE KEY UPDATE minutos = VALUES(minutos), ultima_linea = VALUES(ultima_linea), estado = 'enviando'",
                        $clave + [':r' => $l['fm_registro'], ':n' => $l['numero'], ':m' => $minutos, ':u' => $ultima]
                    ));
                } catch (FileMakerError $ex) {
                    // Rechazada por FileMaker al enviarla: seguro que no está. Si falla al leer, el estado anterior sigue valiendo
                    if ($ex->getCode() !== 0) {
                        query("UPDATE fm_lineas SET estado = 'pendiente' WHERE fichaje_id = :f AND bono_id = :b", $clave);
                    }
                    throw $ex;
                }
                query("UPDATE fm_lineas SET estado = 'hecha' WHERE fichaje_id = :f AND bono_id = :b", $clave);
                query('UPDATE bono_consumos SET anotado = 1 WHERE fichaje_id = :f AND bono_id = :b', $clave);
            }
            return null;
        } catch (FileMakerError $ex) {
            return fmTextoError($ex);
        } finally {
            fmCerrar($abiertos);
        }
    });
    if ($f['tipo'] === 'bono') {
        sincronizarBonos($cid, true);
    }
    return $error;
}

/** ¿Sigue en FileMaker el parte enlazado a un fichaje? Lanza FileMakerError si no se puede saber. */
function fmParteExiste(int $fichajeId): bool
{
    $registro = (int) query('SELECT fm_registro FROM fm_lineas WHERE fichaje_id = :f AND bono_id = 0', [':f' => $fichajeId])->fetchColumn();
    if (!$registro) {
        return false;
    }
    $fm = fmAbrir('partes');
    try {
        $fm->registro(FM_PARTES_PRESENTACION, $registro);
        return true;
    } catch (FileMakerError $ex) {
        return $ex->getCode() === 101 ? false : throw $ex;
    } finally {
        fmCerrar([$fm]);
    }
}

/** Cierra sesiones. Si falla, caducan solas. */
function fmCerrar(array $abiertos): void
{
    foreach ($abiertos as $fm) {
        try {
            $fm->cerrar();
        } catch (FileMakerError) {
        }
    }
}

/** Horas de un bono nuevo: las mismas que el que se acaba o, si no hay, que el último del cliente. */
function horasBonoNuevo(int $clienteId, int $fichajeId = 0): int
{
    $c = $fichajeId ? consumosDeFichaje($fichajeId) : [];
    $min = $c ? bono((int) end($c)['bono_id'])['minutos'] : query(
        'SELECT minutos FROM bonos b WHERE cliente_id = :c AND ' . sqlBonoValido('b') . ' ORDER BY ' . sqlUltimoBono('b') . ' LIMIT 1',
        [':c' => $clienteId]
    )->fetchColumn();
    if (!$min && fmEscribe()) {
        try {
            $fmId = fmIdCliente($clienteId);
            $filas = $fmId === null ? [] : fmBuscar('bonos', 'BonosDeClientes', ['id_Cliente' => "==$fmId"]);
            usort($filas, fn ($a, $b) => (int) $b['fieldData']['numeroBono'] <=> (int) $a['fieldData']['numeroBono']);
            $min = (FileMaker::numero($filas[0]['fieldData']['LimiteHorasBono'] ?? '') ?? 0) * 60;
        } catch (FileMakerError) {      // sin conexión tampoco se puede crear: el valor solo se enseña
        }
    }
    return (int) round(($min ?: BONO_HORAS * 60) / 60);
}

/** Crea en FileMaker un bono y su albarán. Devuelve null si ha ido bien o el motivo si no. */
function crearBonoFm(int $clienteId, int $horas, string $tecnico): ?string
{
    if (!in_array($horas, FM_LIMITES, true)) {
        return "No hay producto para un bono de $horas h. Créalo en FileMaker.";
    }
    return fmConBloqueo($clienteId, function () use ($clienteId, $horas, $tecnico): ?string {
        $bonos = null;
        try {
            $fmId = fmIdCliente($clienteId);
            if ($fmId === null) {
                return 'Este cliente no está vinculado con FileMaker.';
            }
            $bonos = fmAbrir('bonos');
            query('UPDATE clientes SET fm_bono_pedido = 1 WHERE id = :c', [':c' => $clienteId]);
            try {
                $nuevo = fmCrearBono($bonos, $fmId, $horas);
            } catch (FileMakerError $ex) {
                if ($ex->getCode() !== 0) {
                    query('UPDATE clientes SET fm_bono_pedido = 0 WHERE id = :c', [':c' => $clienteId]);
                }
                throw $ex;
            }
        } catch (FileMakerError $ex) {
            return fmTextoError($ex);
        } finally {
            fmCerrar(array_filter([$bonos]));
        }
        if ($aviso = sincronizarBonos($clienteId, true)) {
            return $aviso;
        }
        query('UPDATE bonos SET fm_completar = 1 WHERE fm_id = :f AND fm_albaran IS NULL', [':f' => $nuevo]);
        return null;
    }) ?? completarBonosFm($clienteId, $tecnico);
}

/** Tras leer los bonos de un cliente: si se pidió uno y se cortó la conexión, es el que ha aparecido nuevo y sin albarán. */
function reconocerBonoPedido(int $clienteId): void
{
    if (query('SELECT fm_bono_pedido FROM clientes WHERE id = :c', [':c' => $clienteId])->fetchColumn()) {
        query('UPDATE bonos SET fm_completar = 1 WHERE cliente_id = :c AND activo = 1 AND fm_id IS NOT NULL AND fm_albaran IS NULL
                  AND minutos_previos = 0 AND fecha >= CURDATE() - INTERVAL 1 DAY ORDER BY fm_id DESC LIMIT 1', [':c' => $clienteId]);
        query('UPDATE clientes SET fm_bono_pedido = 0 WHERE id = :c', [':c' => $clienteId]);
    }
}

/** Pone su albarán a los bonos creados desde la app que aún no lo tengan. Devuelve null o el motivo. */
function completarBonosFm(int $clienteId, string $tecnico): ?string
{
    return fmConBloqueo($clienteId, function () use ($clienteId, $tecnico): ?string {
        $faltan = query('SELECT id, fm_id, codigo, minutos FROM bonos WHERE cliente_id = :c AND fm_completar = 1 ORDER BY id', [':c' => $clienteId])->fetchAll();
        $abiertos = [];
        try {
            foreach ($faltan as $b) {
                $abiertos = $abiertos ?: [fmAbrir('bonos'), fmAbrir('albaran')];
                $a = fmCrearAlbaran($abiertos[0], $abiertos[1], (int) $b['fm_id'], $tecnico);
                query('UPDATE bonos SET fm_completar = 0, fm_albaran = :a WHERE id = :b', [':a' => (string) $a['id'], ':b' => $b['id']]);
                $total = FileMaker::numero($a['Importe_TOTAL']) ?? 0;
                $creado = "Se ha creado el bono {$b['codigo']} de " . horasMin($b['minutos']) . " con el albarán {$a['id']}";
                if (!$a['cuadra']) {
                    flash('danger', "$creado, pero el importe del albarán no cuadra con su línea. Corrígelo en FileMaker antes de facturarlo.");
                }
                if ((int) $b['minutos'] !== FM_HORAS_TARIFA * 60) {
                    flash('warning', "$creado. Hay que ajustar su precio en FileMaker según el acuerdo con el cliente.");
                } elseif ($a['cuadra']) {
                    flash('success', "$creado (" . dinero($total) . ').');
                }
            }
            return null;
        } catch (FileMakerError $ex) {
            return 'El bono está creado, pero falta su albarán. ' . fmTextoError($ex);
        } finally {
            fmCerrar($abiertos);
        }
    });
}

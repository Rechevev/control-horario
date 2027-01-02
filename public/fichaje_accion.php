<?php
/**
 * Acciones del temporizador y de los fichajes. Solo POST (+ CSRF central).
 *   accion = iniciar | guardar | detener | continuar | facturado | facturar_lote
 *            detener_conexion | sumar_conexion | descartar_conexion   (AnyDesk)
 * Toda acción sobre un fichaje existente pasa por requireOwned() + writeGuard().
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

if (!isPost()) {
    redirect('temporizador.php');
}

$accion = input('accion');
$ajax   = input('ajax') === '1';

/** Vuelve a una página local de la app (nunca a una URL externa). */
function volver(string $porDefecto): never
{
    redirect(destinoVolver(input('volver'), $porDefecto));
}

/** Al terminar un fichaje se confirma cómo se cobra (y si hace falta un bono nuevo). Lo personal no se cierra: ya está guardado. */
function irACierre(int $id): never
{
    if (findOwned('fichajes', $id)['personal'] ?? 0) {
        flash('success', 'Tiempo personal guardado.');
        volver('temporizador.php');
    }
    dejarPorCerrar($id);
    redirect('fichaje_cierre.php?' . http_build_query(['id' => $id, 'volver' => destinoVolver(input('volver'), 'temporizador.php')]));
}

function responderJson(array $datos, int $codigo = 200): never
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Lee y valida los campos comunes del formulario del temporizador.
 * Crea el cliente/proyecto en el catálogo si se escribió uno nuevo.
 * $f es el fichaje que se está modificando, si ya existe.
 */
function leerCampos(?array $f = null): array
{
    $errores = [];
    $coste = parseDecimal(input('coste_hora'));
    if ($coste === false) {
        $errores[] = 'El coste por hora no es un número válido.';
        $coste = null;
    }
    $descripcion = input('descripcion');
    $motivo = input('motivo');
    $personal = input('ambito') === 'personal';
    if ($personal && $f && (int) $f['usuario_id'] !== currentUserId()) {
        $errores[] = 'Solo puedes marcar como personales tus propios fichajes.';
    }
    if (!$f && $motivo === '' && !$personal) {
        $errores[] = 'Indica el motivo de la intervención.';
    } elseif (mb_strlen($motivo) > 500) {
        $errores[] = 'El motivo es demasiado largo (500 caracteres como mucho).';
    }
    if (mb_strlen($descripcion) > 20000) {
        $errores[] = 'La descripción es demasiado larga.';
    }
    $clienteId = null;
    $proyectoId = null;
    $tipo = 'facturable';
    if (!$errores) {
        $clienteId = resolverCliente(intParam($_POST, 'cliente_id'), input('cliente_nombre'), $personal);
        if (!$clienteId) {
            $errores[] = 'Indica el cliente.';
        } else {
            $proyectoId = resolverProyecto($clienteId, intParam($_POST, 'proyecto_id'), input('proyecto_nombre'), $coste);
            if ($coste === null && $proyectoId) {
                $tarifa = proyecto($proyectoId)['coste_hora'] ?? null;
                $coste = $tarifa !== null ? (float) $tarifa : null;
            }
            completarTarifaProyecto($proyectoId, $coste);
            $tipo = $personal ? 'facturable' : tipoPost($clienteId);
        }
    }
    $marcado = isset($_POST['facturado']);
    if ($marcado && $clienteId && !puedeFacturarse($clienteId, $personal, $f)) {
        $marcado = (bool) ($f['facturado'] ?? false);
    }
    return [[
        'personal'    => (int) $personal,
        'cliente_id'  => $clienteId,
        'proyecto_id' => $proyectoId,
        'tipo'        => $tipo,
        'coste_hora'  => $coste,
        'motivo'      => $motivo !== '' ? $motivo : null,
        'descripcion' => $descripcion !== '' ? $descripcion : null,
        'facturado'   => facturadoSegunTipo($tipo, $marcado, $f),
    ], $errores];
}

function actualizarFichaje(array $f, array $d): void
{
    if (fichajeAnotado((int) $f['id'])) {
        abort(409, AVISO_ANOTADO);
    }
    [$guard, $gp] = writeGuard();
    query(
        "UPDATE fichajes
            SET exceso_aparte = IF(tipo = :t0 AND cliente_id = :c0, exceso_aparte, 0),
                por_cerrar = IF(:pe = 1, 0, por_cerrar), personal = :pe2, tipo = :t, cliente_id = :c, proyecto_id = :p, coste_hora = :ch, motivo = :mo, descripcion = :d,
                facturado = :fa, facturado_en = IF(:fa2 = 1, COALESCE(facturado_en, CURDATE()), NULL)
          WHERE id = :id $guard",
        [':pe' => $d['personal'], ':pe2' => $d['personal'], ':c' => $d['cliente_id'], ':p' => $d['proyecto_id'], ':ch' => $d['coste_hora'], ':mo' => $d['motivo'], ':d' => $d['descripcion'],
         ':fa' => $d['facturado'], ':fa2' => $d['facturado'], ':id' => $f['id'],
         ':t0' => $d['tipo'], ':c0' => $d['cliente_id'], ':t' => $d['tipo']] + $gp
    );
    repartirEnBonos((int) $f['id']);
}

/** Conexión propia aún sin fichaje, bloqueada hasta el commit. Si ya se asignó, lleva a su fichaje. */
function conexionPendiente(?int $id): array
{
    $cx = anydeskInstalado() ? query(
        'SELECT * FROM conexiones_anydesk WHERE id = :id AND usuario_id = :u FOR UPDATE',
        [':id' => $id, ':u' => currentUserId()]
    )->fetch() : null;
    if ($cx && !$cx['fichaje_id'] && !$cx['descartada']) {
        return $cx;
    }
    db()->rollBack();
    if (!$cx) {
        abort(404, 'La conexión no existe o no es tuya.');
    }
    flash('warning', $cx['fichaje_id'] ? 'Esa conexión ya tenía cliente.' : 'Esa conexión estaba descartada.');
    redirect('temporizador.php' . ($cx['fichaje_id'] ? "?id={$cx['fichaje_id']}" : ''));
}

function vincularConexion(int $conexionId, int $fichajeId): void
{
    query(
        'UPDATE conexiones_anydesk SET fichaje_id = :f WHERE id = :id AND usuario_id = :u',
        [':f' => $fichajeId, ':id' => $conexionId, ':u' => currentUserId()]
    );
}

switch ($accion) {

    // ---------------------------------------------------------------- Iniciar
    case 'iniciar':
        $conexionId = intParam($_POST, 'conexion_id');
        [$d, $errores] = leerCampos();
        if ($errores) {
            $_SESSION['temporizador_previo'] = $_POST;
            foreach ($errores as $err) {
                flash('danger', $err);
            }
            redirect('temporizador.php?' . ($conexionId ? "conexion=$conexionId" : 'nuevo=1'));
        }
        // Conexión de AnyDesk: el fichaje toma sus horas de inicio y, si ya terminó, de fin.
        // Se bloquea la fila para que un doble envío no cree dos fichajes.
        $inicio = ahora();
        $fin = null;
        db()->beginTransaction();
        if ($conexionId) {
            $cx = conexionPendiente($conexionId);
            $inicio = $cx['inicio'];
            $fin = $cx['fin'];
        }
        // El temporizador siempre es del usuario que lo pulsa (también si es admin)
        query(
            'INSERT INTO fichajes (usuario_id, personal, cliente_id, proyecto_id, tipo, motivo, descripcion, inicio, fin, coste_hora, facturado, facturado_en)
             VALUES (:u, :pe, :c, :p, :t, :mo, :d, :i, :f, :ch, :fa, IF(:fa2 = 1, CURDATE(), NULL))',
            [':u' => currentUserId(), ':pe' => $d['personal'], ':c' => $d['cliente_id'], ':p' => $d['proyecto_id'], ':mo' => $d['motivo'], ':d' => $d['descripcion'],
             ':t' => $d['tipo'], ':i' => $inicio, ':f' => $fin, ':ch' => $d['coste_hora'], ':fa' => $d['facturado'], ':fa2' => $d['facturado']]
        );
        $id = (int) db()->lastInsertId();
        if ($conexionId) {
            vincularConexion($conexionId, $id);
        }
        db()->commit();
        if ($fin !== null) {
            repartirEnBonos($id);
            irACierre($id);
        }
        flash('success', $conexionId ? 'Cliente guardado. El temporizador sigue en marcha.' : 'Temporizador iniciado.');
        redirect("temporizador.php?id=$id");

    // ------------------------------------------------- Guardar (autoguardado)
    case 'guardar':
        $f = requireOwned('fichajes', $_POST['id'] ?? null);
        [$d, $errores] = leerCampos($f);
        if ($errores) {
            $ajax ? responderJson(['ok' => false, 'error' => implode(' ', $errores)], 422) : null;
            foreach ($errores as $err) {
                flash('danger', $err);
            }
            redirect("temporizador.php?id={$f['id']}");
        }
        actualizarFichaje($f, $d);
        if ($ajax) {
            responderJson(['ok' => true, 'hora' => date('H:i:s'), 'cliente_id' => $d['cliente_id'], 'proyecto_id' => $d['proyecto_id']]);
        }
        flash('success', 'Cambios guardados.');
        redirect("temporizador.php?id={$f['id']}");

    // ---------------------------------------------------------------- Detener
    // detener_conexion: con la hora a la que terminó la conexión de AnyDesk
    case 'detener':
    case 'detener_conexion':
        $f = requireOwned('fichajes', $_POST['id'] ?? null);
        // Desde el formulario principal se guardan también los campos editados
        if (input('con_datos') === '1') {
            [$d, $errores] = leerCampos($f);
            if ($errores) {
                foreach ($errores as $err) {
                    flash('danger', $err);
                }
                redirect("temporizador.php?id={$f['id']}");
            }
            actualizarFichaje($f, $d);
        }
        if ($f['fin'] === null) {
            $fin = ahora();
            if ($accion === 'detener_conexion') {
                $fin = conexionesDeFichaje((int) $f['id'])['fin'] ?? $fin;
                $fin = max($fin, $f['inicio']);
            }
            [$guard, $gp] = writeGuard();
            query("UPDATE fichajes SET fin = :fin WHERE id = :id AND fin IS NULL $guard", [':fin' => $fin, ':id' => $f['id']] + $gp);
            repartirEnBonos((int) $f['id']);
            irACierre((int) $f['id']);
        }
        volver('temporizador.php');

    // ------------------------ AnyDesk: sumar la conexión a un temporizador activo
    case 'sumar_conexion':
        $f = requireOwned('fichajes', $_POST['id'] ?? null);
        $conexionId = intParam($_POST, 'conexion_id');
        if ($f['fin'] !== null || (int) $f['usuario_id'] !== currentUserId()) {
            flash('danger', 'Ese temporizador ya no está en marcha.');
            redirect("temporizador.php?conexion=$conexionId");
        }
        db()->beginTransaction();
        conexionPendiente($conexionId);
        vincularConexion($conexionId, (int) $f['id']);
        db()->commit();
        flash('success', 'Conexión sumada al temporizador en marcha.');
        redirect("temporizador.php?id={$f['id']}");

    // ---------------------------------------- AnyDesk: conexión que no se ficha
    case 'descartar_conexion':
        $cx = conexionPropia(intParam($_POST, 'conexion_id')) ?? abort(404, 'La conexión no existe o no es tuya.');
        query(
            'UPDATE conexiones_anydesk SET descartada = 1 WHERE id = :id AND usuario_id = :u AND fichaje_id IS NULL',
            [':id' => $cx['id'], ':u' => currentUserId()]
        );
        flash('success', 'Conexión descartada: no se ficha.');
        redirect('temporizador.php');

    // ------------------------------------------- Continuar (nuevo con lo mismo)
    case 'continuar':
        $f = requireOwned('fichajes', $_POST['id'] ?? null);
        query(
            'INSERT INTO fichajes (usuario_id, personal, cliente_id, proyecto_id, tipo, motivo, inicio, coste_hora)
             VALUES (:u, :pe, :c, :p, :t, :d, :i, :ch)',
            [':u' => currentUserId(), ':pe' => $f['personal'], ':c' => $f['cliente_id'], ':p' => $f['proyecto_id'], ':d' => $f['motivo'],
             ':t' => $f['tipo'], ':i' => ahora(), ':ch' => $f['coste_hora']]
        );
        $id = (int) db()->lastInsertId();
        flash('success', 'Nuevo temporizador iniciado con el mismo cliente y motivo.');
        redirect("temporizador.php?id=$id");

    // ----------------------------------------------- Marcar facturado (uno)
    case 'facturado':
        $f = requireOwned('fichajes', $_POST['id'] ?? null);
        $valor = input('valor') === '1' ? 1 : 0;
        $falta = $valor && !puedeFacturarse((int) $f['cliente_id'], (bool) $f['personal'], $f);
        $falta || marcarFacturado((int) $f['id'], (bool) $valor);
        if ($ajax) {
            responderJson(['ok' => !$falta, 'facturado' => $falta ? 0 : $valor]);
        }
        if ($falta) {
            flash('warning', faltaEnFm((int) $f['cliente_id']) ? AVISO_SIN_VINCULO : 'Cierra antes la intervención: su cliente ya está en FileMaker.');
            volver('fichajes.php');
        }
        flash('success', $valor ? 'Marcado como facturado.' : 'Marcado como pendiente de facturar.');
        volver('fichajes.php');

    // -------------------------------------- Marcar facturado (selección)
    case 'facturar_lote':
        $ids = array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])), fn ($i) => $i > 0);
        $valor = input('valor') === '1' ? 1 : 0;
        $n = $sin = 0;
        foreach (array_unique($ids) as $id) {
            if ($f = findOwned('fichajes', $id)) {     // ignora en silencio los que no son suyos
                if ($valor && !$f['facturado'] && !puedeFacturarse((int) $f['cliente_id'], (bool) $f['personal'], $f)) {
                    $sin++;
                    continue;
                }
                $n += (int) marcarFacturado($id, (bool) $valor);
            }
        }
        flash('success', $n === 1 ? '1 fichaje actualizado.' : "$n fichajes actualizados.");
        $sin && flash('warning', ($sin === 1 ? '1 no se ha marcado' : "$sin no se han marcado") . ': falta su cliente en FileMaker o cerrar la intervención.');
        volver('fichajes.php');

    default:
        abort(404);
}

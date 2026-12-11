<?php
/**
 * Acciones del temporizador y de los fichajes. Solo POST (+ CSRF central).
 *   accion = iniciar | guardar | detener | continuar | facturado | facturar_lote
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
    $v = input('volver');
    redirect(preg_match('/^[a-z_]+\.php(\?[^\s]*)?$/', $v) ? $v : $porDefecto);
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
 */
function leerCampos(): array
{
    $errores = [];
    $coste = parseDecimal(input('coste_hora'));
    if ($coste === false) {
        $errores[] = 'El coste por hora no es un número válido.';
        $coste = null;
    }
    $descripcion = input('descripcion');
    if (mb_strlen($descripcion) > 20000) {
        $errores[] = 'La descripción es demasiado larga.';
    }
    $clienteId = null;
    $proyectoId = null;
    if (!$errores) {
        $clienteId = resolverCliente(intParam($_POST, 'cliente_id'), input('cliente_nombre'));
        if (!$clienteId) {
            $errores[] = 'Indica el cliente.';
        } else {
            $proyectoId = resolverProyecto($clienteId, intParam($_POST, 'proyecto_id'), input('proyecto_nombre'), $coste);
            if ($coste === null && $proyectoId) {
                $tarifa = proyecto($proyectoId)['coste_hora'] ?? null;
                $coste = $tarifa !== null ? (float) $tarifa : null;
            }
            completarTarifaProyecto($proyectoId, $coste);
        }
    }
    return [[
        'cliente_id'  => $clienteId,
        'proyecto_id' => $proyectoId,
        'coste_hora'  => $coste,
        'descripcion' => $descripcion !== '' ? $descripcion : null,
        'facturado'   => isset($_POST['facturado']) ? 1 : 0,
    ], $errores];
}

function actualizarFichaje(array $f, array $d): void
{
    [$guard, $gp] = writeGuard();
    query(
        "UPDATE fichajes
            SET cliente_id = :c, proyecto_id = :p, coste_hora = :ch, descripcion = :d,
                facturado = :fa, facturado_en = IF(:fa2 = 1, COALESCE(facturado_en, CURDATE()), NULL)
          WHERE id = :id $guard",
        [':c' => $d['cliente_id'], ':p' => $d['proyecto_id'], ':ch' => $d['coste_hora'], ':d' => $d['descripcion'],
         ':fa' => $d['facturado'], ':fa2' => $d['facturado'], ':id' => $f['id']] + $gp
    );
}

switch ($accion) {

    // ---------------------------------------------------------------- Iniciar
    case 'iniciar':
        [$d, $errores] = leerCampos();
        if ($errores) {
            $_SESSION['temporizador_previo'] = $_POST;
            foreach ($errores as $err) {
                flash('danger', $err);
            }
            redirect('temporizador.php?nuevo=1');
        }
        // El temporizador siempre es del usuario que lo pulsa (también si es admin)
        query(
            'INSERT INTO fichajes (usuario_id, cliente_id, proyecto_id, descripcion, inicio, coste_hora, facturado, facturado_en)
             VALUES (:u, :c, :p, :d, :i, :ch, :fa, IF(:fa2 = 1, CURDATE(), NULL))',
            [':u' => currentUserId(), ':c' => $d['cliente_id'], ':p' => $d['proyecto_id'], ':d' => $d['descripcion'],
             ':i' => ahora(), ':ch' => $d['coste_hora'], ':fa' => $d['facturado'], ':fa2' => $d['facturado']]
        );
        $id = (int) db()->lastInsertId();
        flash('success', 'Temporizador iniciado.');
        redirect("temporizador.php?id=$id");

    // ------------------------------------------------- Guardar (autoguardado)
    case 'guardar':
        $f = requireOwned('fichajes', $_POST['id'] ?? null);
        [$d, $errores] = leerCampos();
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
    case 'detener':
        $f = requireOwned('fichajes', $_POST['id'] ?? null);
        // Desde el formulario principal se guardan también los campos editados
        if (input('con_datos') === '1') {
            [$d, $errores] = leerCampos();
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
            [$guard, $gp] = writeGuard();
            query("UPDATE fichajes SET fin = :fin WHERE id = :id AND fin IS NULL $guard", [':fin' => $fin, ':id' => $f['id']] + $gp);
            $seg = strtotime($fin) - strtotime($f['inicio']);
            flash('success', 'Temporizador detenido: ' . duracion($seg) . '.');
        }
        volver('temporizador.php');

    // ------------------------------------------- Continuar (nuevo con lo mismo)
    case 'continuar':
        $f = requireOwned('fichajes', $_POST['id'] ?? null);
        query(
            'INSERT INTO fichajes (usuario_id, cliente_id, proyecto_id, descripcion, inicio, coste_hora)
             VALUES (:u, :c, :p, :d, :i, :ch)',
            [':u' => currentUserId(), ':c' => $f['cliente_id'], ':p' => $f['proyecto_id'], ':d' => $f['descripcion'],
             ':i' => ahora(), ':ch' => $f['coste_hora']]
        );
        $id = (int) db()->lastInsertId();
        flash('success', 'Nuevo temporizador iniciado con los mismos datos.');
        redirect("temporizador.php?id=$id");

    // ----------------------------------------------- Marcar facturado (uno)
    case 'facturado':
        $f = requireOwned('fichajes', $_POST['id'] ?? null);
        $valor = input('valor') === '1' ? 1 : 0;
        [$guard, $gp] = writeGuard();
        query(
            "UPDATE fichajes SET facturado = :v, facturado_en = IF(:v2 = 1, COALESCE(facturado_en, CURDATE()), NULL) WHERE id = :id $guard",
            [':v' => $valor, ':v2' => $valor, ':id' => $f['id']] + $gp
        );
        if ($ajax) {
            responderJson(['ok' => true, 'facturado' => $valor]);
        }
        flash('success', $valor ? 'Marcado como facturado.' : 'Marcado como pendiente de facturar.');
        volver('fichajes.php');

    // -------------------------------------- Marcar facturado (selección)
    case 'facturar_lote':
        $ids = array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])), fn ($i) => $i > 0);
        $valor = input('valor') === '1' ? 1 : 0;
        $n = 0;
        [$guard, $gp] = writeGuard();
        foreach (array_unique($ids) as $id) {
            if (findOwned('fichajes', $id)) {     // ignora en silencio los que no son suyos
                $n += query(
                    "UPDATE fichajes SET facturado = :v, facturado_en = IF(:v2 = 1, COALESCE(facturado_en, CURDATE()), NULL) WHERE id = :id $guard",
                    [':v' => $valor, ':v2' => $valor, ':id' => $id] + $gp
                )->rowCount();
            }
        }
        flash('success', $n === 1 ? '1 fichaje actualizado.' : "$n fichajes actualizados.");
        volver('fichajes.php');

    default:
        abort(404);
}

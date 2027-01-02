<?php
/**
 * Trae los clientes de FileMaker. Lo que hay allí manda: nombres, altas y bajas.
 *   clientes_sincronizar.php            todos, con los que aún no están allí
 *   clientes_sincronizar.php?id=5&q=..  uno solo: lo busca por el nombre y, si se llama distinto, se elige
 * Los clientes personales no aparecen aquí.
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();
if (!fmActivo()) {
    redirect('clientes.php');
}

const POR_PANTALLA = 100;
$id = intParam($_GET, 'id');
$volver = destinoVolver($_GET['volver'] ?? null, $id ? 'clientes.php' : 'clientes_sincronizar.php');
$error = null;

/** Página a la que se vuelve, si era la ficha de un cliente que se ha unido con otro. */
function volverA(string $volver, int $antes, int $ahora): string
{
    return $volver === "cliente_form.php?id=$antes" ? "cliente_form.php?id=$ahora" : $volver;
}

/** Avisa de las intervenciones del usuario que esperaban a su cliente. */
function avisarListas(): void
{
    $n = count(array_filter(fichajesPorCerrar(currentUserId()), fn ($f) => !$f['falta']));
    $n && flash('success', $n === 1 ? 'Tienes 1 intervención lista para cerrar.' : "Tienes $n intervenciones listas para cerrar.");
}

if ($id) {
    // --- Un cliente --------------------------------------------------------------
    $c = cliente($id);
    if (!$c || $c['personal_de'] !== null) {
        abort(404, 'El cliente no existe.');
    }
    if ($c['fm_id'] !== null) {
        flash('success', "«{$c['nombre']}» ya está en FileMaker con el n.º {$c['fm_id']}.");
        redirect($volver);
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    $filas = [];
    try {
        $elegido = isPost() ? intParam($_POST, 'fm_id') : null;
        $x = null;
        if ($elegido) {
            $nombre = fmNombreCliente($elegido);
            $x = $nombre ? ['fm' => $elegido, 'nombre' => $nombre] : null;
            $x || flash('danger', 'Ese cliente ya no está en FileMaker.');
        } elseif ($q === '') {
            $x = fmMismoCliente($c['nombre']);
        }
        if ($x) {
            $queda = unirConFm($id, $x['fm'], $x['nombre']);
            flash('success', "Sincronizado: es «{$x['nombre']}», n.º {$x['fm']} de FileMaker.");
            redirect(volverA($volver, $id, $queda));
        }
        if ($q !== '') {
            $filas = fmBuscarClientes($q, 30);
        } else {
            // El nombre sin la forma jurídica; si no sale nada, su palabra más larga
            $q = raizNombre($c['nombre']) ?: $c['nombre'];
            $filas = fmBuscarClientes($q, 30);
            if (!$filas) {
                $palabras = explode(' ', $q);
                usort($palabras, fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
                $filas = fmBuscarClientes($q = $palabras[0], 30);
            }
        }
    } catch (FileMakerError $ex) {
        $error = $ex->getMessage();
    }
    $enApp = query('SELECT fm_id, 1 FROM clientes WHERE fm_id IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR);
} else {
    // --- Todos ---------------------------------------------------------------------
    if (isPost() && input('accion') === 'unir') {
        requireAdmin();
        $n = 0;
        foreach (is_array($_POST['fm'] ?? null) ? $_POST['fm'] : [] as $cid => $fmId) {
            $nombre = (int) $fmId ? query('SELECT nombre FROM clientes WHERE fm_id = :f', [':f' => (int) $fmId])->fetchColumn() : false;
            if ($nombre !== false && isset(clientesSinVincular(true)[(int) $cid])) {
                unirConFm((int) $cid, (int) $fmId, $nombre);
                $n++;
            }
        }
        flash($n ? 'success' : 'warning', match ($n) { 0 => 'No has elegido ninguno.', 1 => '1 cliente unido con el suyo de FileMaker.', default => "$n clientes unidos con los suyos de FileMaker." });
        $n && avisarListas();
        redirect('clientes_sincronizar.php');
    }
    if (isPost()) {
        try {
            $r = sincronizarClientes();
            $partes = array_filter([
                $r['nuevos'] ? $r['nuevos'] . ($r['nuevos'] === 1 ? ' nuevo' : ' nuevos') : '',
                $r['unidos'] ? $r['unidos'] . ($r['unidos'] === 1 ? ' que ya tenías aquí, unido' : ' que ya tenías aquí, unidos') : '',
                $r['nombres'] ? $r['nombres'] . ' con el nombre cambiado' : '',
                $r['bajas'] ? $r['bajas'] . ' que ya no está' . ($r['bajas'] === 1 ? '' : 'n') . ' allí' : '',
            ]);
            flash('success', 'Clientes sincronizados con FileMaker' . ($partes ? ': ' . implode(', ', $partes) . '.' : '. No había cambios.'));
            avisarListas();
        } catch (FileMakerError $ex) {
            flash('danger', $ex->getMessage());
        }
        redirect($volver);
    }
    $sueltos = clientesSinVincular(true);
    $archivados = array_diff_key($sueltos, clientesSinVincular());        // quitados de la lista, con trabajos hechos
    // Los parecidos salen de lo último que se trajo de FileMaker
    $deFm = query('SELECT fm_id, nombre FROM clientes WHERE fm_id IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR);
    $pares = emparejarClientes($sueltos, $deFm);
    uasort($pares, fn ($a, $b) => !$a['opciones'] <=> !$b['opciones']);
    $conOpciones = isAdmin() && array_filter(array_column($pares, 'opciones'));
}

$sinSelector = true;
$pageTitle = 'Sincronizar con FileMaker';
require __DIR__ . '/../templates/header.php';
?>
<?php if ($error !== null): ?>
  <div class="alert alert-warning">No se ha podido leer FileMaker. <?= e($error) ?></div>
<?php endif; ?>

<?php if ($id): ?>
<section class="card narrow">
  <div class="card-head"><h3><?= e($c['nombre']) ?></h3></div>
  <?php if ($error === null): ?>
    <p>Todavía no está en FileMaker con ese nombre. Crea allí su ficha y vuelve a pulsar «Sincronizar». Mientras tanto puedes contar el tiempo, pero no facturarlo.</p>
  <?php endif; ?>
  <div class="form-actions">
    <a href="<?= e($volver) ?>" class="btn btn-ghost">Volver</a>
    <a href="clientes_sincronizar.php?<?= e(http_build_query(['id' => $id, 'volver' => $volver])) ?>" class="btn btn-primary"><?= icon('repeat') ?> Sincronizar</a>
  </div>
</section>
<?php if ($error === null): ?>
<section class="card narrow">
  <div class="card-head"><h3>¿Está allí con otro nombre?</h3></div>
  <form method="get" class="search search-row">
    <input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="volver" value="<?= e($volver) ?>">
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Nombre en FileMaker…" aria-label="Nombre en FileMaker">
    <button class="btn">Buscar</button>
  </form>
  <?php if (!$filas): ?>
    <p class="muted">Ninguno coincide. Prueba con otra palabra del nombre.</p>
  <?php else: ?>
    <form method="post" data-confirm="¿Es este cliente? Sus intervenciones pasarán a él y no se puede deshacer." action="clientes_sincronizar.php?<?= e(http_build_query(['id' => $id, 'volver' => $volver, 'q' => $q])) ?>">
      <?= csrfField() ?>
      <div class="table-wrap"><table class="table"><tbody>
        <?php foreach ($filas as $x): ?>
          <tr>
            <td><strong><?= e($x['nombre']) ?></strong><div class="muted small">N.º <?= $x['fm'] ?><?= isset($enApp[$x['fm']]) ? ' · ya lo tienes en la aplicación: se juntarán los dos' : '' ?></div></td>
            <td class="right"><button class="btn btn-sm" name="fm_id" value="<?= $x['fm'] ?>">Es este</button></td>
          </tr>
        <?php endforeach; ?>
      </tbody></table></div>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php else: ?>
<section class="card">
  <form method="post" class="card-head" style="margin: 0">
    <?= csrfField() ?>
    <div><h3>Clientes de FileMaker</h3><p class="muted small" style="margin: 4px 0 0"><?= count($deFm) ?> en la aplicación. Al sincronizar se traen los nuevos y los cambios de nombre.</p></div>
    <button class="btn btn-primary"><?= icon('repeat') ?> Sincronizar ahora</button>
  </form>
</section>
<?php if ($sueltos): ?>
<form method="post">
  <?= csrfField() ?>
  <input type="hidden" name="accion" value="unir">
  <section class="card">
    <div class="card-head"><h3>Todavía no están en FileMaker (<?= count($sueltos) ?>)</h3></div>
    <p class="muted small">Crea allí su ficha y sincroniza. Hasta entonces se cuenta su tiempo, pero no se puede facturar. Si alguno ya está con otro nombre, di cuál es y se juntarán.</p>
    <?php if (count($sueltos) > POR_PANTALLA): ?><p class="muted small">Se enseñan los primeros <?= POR_PANTALLA ?>.</p><?php endif; ?>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>En la aplicación</th><?php if ($conOpciones): ?><th>Parecidos en FileMaker</th><?php endif; ?><th></th></tr></thead>
      <tbody><?php foreach (array_slice($pares, 0, POR_PANTALLA, true) as $cid => $p): ?>
        <tr>
          <td><strong><?= e($sueltos[$cid]) ?></strong><?php if (isset($archivados[$cid])): ?><div class="muted small">Quitado de la lista; conserva sus trabajos</div><?php endif; ?></td>
          <?php if ($conOpciones): ?><td><?php if ($p['opciones']): ?><select name="fm[<?= (int) $cid ?>]" aria-label="Cliente de FileMaker para <?= e($sueltos[$cid]) ?>">
            <option value="">Es nuevo</option>
            <?php foreach ($p['opciones'] as $fm => $nombre): ?><option value="<?= $fm ?>"><?= e($nombre) ?> · n.º <?= $fm ?></option><?php endforeach; ?>
          </select><?php endif; ?></td><?php endif; ?>
          <td class="right"><a href="clientes_sincronizar.php?id=<?= (int) $cid ?>&volver=clientes_sincronizar.php">Buscar</a></td>
        </tr>
      <?php endforeach; ?></tbody>
    </table></div>
    <?php if ($conOpciones): ?><div class="form-actions"><button class="btn btn-primary">Juntar los elegidos</button></div><?php endif; ?>
  </section>
</form>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../templates/footer.php';

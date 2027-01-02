<?php
/**
 * Une los clientes de la app con los de FileMaker por su número.
 *   clientes_vincular.php            todos los que faltan, con los parecidos a elegir (admin)
 *   clientes_vincular.php?id=5&q=..  uno solo; lo puede hacer cualquier técnico mientras no esté vinculado
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();
if (!fmActivo()) {
    redirect('clientes.php');
}

const POR_PANTALLA = 100;
$id = intParam($_GET, 'id');
$volver = destinoVolver($_GET['volver'] ?? null, 'clientes.php');
$aqui = fn (array $extra = []) => 'clientes_vincular.php?' . http_build_query(['id' => $id, 'volver' => $volver] + $extra);
$error = null;

if ($id) {
    // --- Un cliente --------------------------------------------------------------
    $c = cliente($id) ?? abort(404, 'El cliente no existe.');
    if ($c['fm_id'] !== null) {
        flash('success', 'Este cliente ya está vinculado con el n.º ' . $c['fm_id'] . ' de FileMaker.');
        redirect($volver);
    }
    if (isPost()) {
        $fmId = intParam($_POST, 'fm_id');
        try {
            $nombre = $fmId ? fmNombreCliente($fmId) : null;
            if ($nombre === null) {
                flash('danger', 'Ese cliente ya no está en FileMaker.');
            } elseif (vincularCliente($id, $fmId)) {
                flash('success', "Vinculado con «{$nombre}», n.º $fmId de FileMaker.");
                redirect($volver);
            } else {
                flash('danger', 'Ese cliente de FileMaker ya es de otro cliente de la aplicación.');
            }
        } catch (FileMakerError $ex) {
            flash('danger', $ex->getMessage());
        }
        redirect($aqui(['q' => input('q')]));
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    $filas = [];
    try {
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
    $usados = query('SELECT fm_id, nombre FROM clientes WHERE fm_id IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR);
} else {
    // --- Todos ---------------------------------------------------------------------
    requireAdmin();
    $sueltos = clientesSinVincular();
    $pares = [];
    try {
        $todos = $sueltos ? fmTodosLosClientes() : [];
        $pares = emparejarClientes($sueltos, $todos, query('SELECT fm_id, nombre FROM clientes WHERE fm_id IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR));
    } catch (FileMakerError $ex) {
        $error = $ex->getMessage();
    }
    $seguros = array_filter($pares, fn ($p) => $p['seguro'] !== null);
    $dudosos = array_filter($pares, fn ($p) => $p['seguro'] === null && $p['opciones']);
    $sin = array_filter($pares, fn ($p) => $p['seguro'] === null && !$p['opciones']);

    if (isPost()) {
        if ($error !== null) {
            flash('danger', $error);
            redirect('clientes_vincular.php');
        }
        $n = $no = 0;
        $elegidos = isset($_POST['seguros']) ? array_map(fn ($p) => $p['seguro'], $seguros) : [];
        foreach (is_array($_POST['fm'] ?? null) ? $_POST['fm'] : [] as $cid => $fmId) {
            if (isset($dudosos[$cid]) && isset($todos[(int) $fmId])) {
                $elegidos[$cid] = (int) $fmId;
            }
        }
        foreach ($elegidos as $cid => $fmId) {
            vincularCliente((int) $cid, $fmId) ? $n++ : $no++;
        }
        $n && flash('success', $n === 1 ? '1 cliente vinculado.' : "$n clientes vinculados.");
        $no && flash('warning', "$no sin vincular: has elegido el mismo cliente de FileMaker para dos.");
        $n || $no || flash('warning', 'No has elegido ninguno.');
        redirect('clientes_vincular.php');
    }
}

$sinSelector = true;
$pageTitle = 'Vincular con FileMaker';
require __DIR__ . '/../templates/header.php';
?>
<?php if ($error !== null): ?>
  <div class="alert alert-warning">No se ha podido leer FileMaker. <?= e($error) ?></div>
<?php endif; ?>

<?php if ($id): ?>
<section class="card narrow">
  <div class="card-head"><h3>¿Cuál es «<?= e($c['nombre']) ?>» en FileMaker?</h3></div>
  <form method="get" class="search search-row">
    <input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="volver" value="<?= e($volver) ?>">
    <input type="search" name="q" value="<?= e($q) ?>" placeholder="Nombre en FileMaker…" aria-label="Nombre en FileMaker">
    <button class="btn">Buscar</button>
  </form>
  <?php if (!$filas && $error === null): ?>
    <p class="muted">Ninguno coincide. Prueba con otra palabra del nombre; si es nuevo, dalo de alta antes en FileMaker.</p>
  <?php elseif ($filas): ?>
    <form method="post" action="<?= e($aqui()) ?>">
      <?= csrfField() ?>
      <input type="hidden" name="q" value="<?= e($q) ?>">
      <div class="table-wrap"><table class="table"><tbody>
        <?php foreach ($filas as $x): ?>
          <tr>
            <td><strong><?= e($x['nombre']) ?></strong><div class="muted small">N.º <?= $x['fm'] ?><?= isset($usados[$x['fm']]) ? ' · ya es «' . e($usados[$x['fm']]) . '» en la aplicación' : '' ?></div></td>
            <td class="right"><?php if (!isset($usados[$x['fm']])): ?><button class="btn btn-sm btn-primary" name="fm_id" value="<?= $x['fm'] ?>">Es este</button><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody></table></div>
    </form>
  <?php endif; ?>
  <div class="form-actions"><a href="<?= e($volver) ?>" class="btn btn-ghost">Volver</a></div>
</section>

<?php elseif ($error === null && !$sueltos): ?>
<section class="card"><div class="empty-state"><?= icon('building') ?><p>Todos los clientes activos están vinculados con FileMaker.</p>
  <a href="clientes.php" class="btn btn-sm">Volver a clientes</a></div></section>

<?php elseif ($error === null): ?>
<form method="post">
  <?= csrfField() ?>
  <?php if ($seguros): ?>
  <section class="card">
    <div class="card-head"><h3>Se llaman igual (<?= count($seguros) ?>)</h3>
      <label class="switch"><input type="checkbox" name="seguros" value="1" checked><span></span> Vincularlos</label></div>
    <div class="table-wrap table-alta"><table class="table">
      <thead><tr><th>En la aplicación</th><th>En FileMaker</th><th class="right">N.º</th></tr></thead>
      <tbody><?php foreach ($seguros as $cid => $p): ?>
        <tr><td><?= e($sueltos[$cid]) ?></td><td><?= e($todos[$p['seguro']]) ?></td><td class="right muted"><?= $p['seguro'] ?></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </section>
  <?php endif; ?>

  <?php if ($dudosos): ?>
  <section class="card">
    <div class="card-head"><h3>Dudosos: elige cuál es (<?= count($dudosos) ?>)</h3></div>
    <?php if (count($dudosos) > POR_PANTALLA): ?><p class="muted small">Se enseñan los primeros <?= POR_PANTALLA ?>. Al guardar aparecen los siguientes.</p><?php endif; ?>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>En la aplicación</th><th>En FileMaker</th><th></th></tr></thead>
      <tbody><?php foreach (array_slice($dudosos, 0, POR_PANTALLA, true) as $cid => $p): ?>
        <tr>
          <td><strong><?= e($sueltos[$cid]) ?></strong><?php if ($p['repetido']): ?><div class="muted small">El que se llama igual ya es «<?= e($p['repetido']) ?>» en la aplicación</div><?php endif; ?></td>
          <td><select name="fm[<?= (int) $cid ?>]" aria-label="Cliente de FileMaker para <?= e($sueltos[$cid]) ?>">
            <option value="">Dejar sin vincular</option>
            <?php foreach ($p['opciones'] as $fm => $nombre): ?><option value="<?= $fm ?>"><?= e($nombre) ?> · n.º <?= $fm ?></option><?php endforeach; ?>
          </select></td>
          <td class="right"><a href="clientes_vincular.php?id=<?= (int) $cid ?>&volver=clientes_vincular.php">Buscar otro</a></td>
        </tr>
      <?php endforeach; ?></tbody>
    </table></div>
  </section>
  <?php endif; ?>

  <?php if ($seguros || $dudosos): ?>
    <div class="form-actions"><a href="clientes.php" class="btn btn-ghost">Volver</a><button class="btn btn-primary">Guardar vínculos</button></div>
  <?php endif; ?>
</form>

<?php if ($sin): ?>
<section class="card">
  <div class="card-head"><h3>Sin nadie parecido (<?= count($sin) ?>)</h3></div>
  <div class="table-wrap table-alta"><table class="table"><tbody>
    <?php foreach ($sin as $cid => $p): ?>
      <tr><td><?= e($sueltos[$cid]) ?><?php if ($p['repetido']): ?><div class="muted small">El que se llama igual ya es «<?= e($p['repetido']) ?>» en la aplicación</div><?php endif; ?></td>
        <td class="right"><a href="clientes_vincular.php?id=<?= (int) $cid ?>&volver=clientes_vincular.php">Buscar</a></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
</section>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/../templates/footer.php';

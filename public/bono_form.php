<?php
/**
 * Alta manual de un bono. Sirve también para los que ya estaban empezados antes de
 * usar la aplicación: se indican las horas ya gastadas y se quita el albarán.
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();
if (fmActivo()) {
    flash('warning', 'Los bonos se crean en FileMaker. Después, pulsa «Actualizar desde FileMaker».');
    redirect('bonos.php');
}

$cli = ($cid = intParam($_GET, 'cliente')) ? cliente($cid) : null;
$v = [
    'cliente_id'     => $cli['id'] ?? '',
    'cliente_nombre' => $cli['nombre'] ?? '',
    'fecha'          => date('Y-m-d'),
    'importe'        => $cli ? decimalInput(importeUltimoBono((int) $cli['id'])) : '',
    'gastadas'       => '',
    'notas'          => '',
    'albaran'        => true,
];
$errores = [];

if (isPost()) {
    foreach (['cliente_id', 'cliente_nombre', 'fecha', 'importe', 'gastadas', 'notas'] as $k) {
        $v[$k] = input($k);
    }
    $v['albaran'] = isset($_POST['albaran']);
    $importe  = parseDecimal($v['importe']);
    $gastadas = parseDecimal($v['gastadas']);
    $d = DateTime::createFromFormat('!Y-m-d', $v['fecha']);

    if ($v['cliente_nombre'] === '') {
        $errores['cliente'] = 'Indica el cliente.';
    }
    if (!$d || $d->format('Y-m-d') !== $v['fecha'] || $v['fecha'] > date('Y-m-d')) {
        $errores['fecha'] = 'Indica una fecha válida, no futura.';
    }
    if ($importe === false) {
        $errores['importe'] = 'Escribe un importe válido, por ejemplo 350,00.';
    }
    if ($gastadas === false || $gastadas > BONO_HORAS || fmod((float) $gastadas * 60, 1) > 0.001) {
        $errores['gastadas'] = 'Escribe las horas entre 0 y ' . BONO_HORAS . ', por ejemplo 3,5.';
    }
    if (!$errores) {
        $clienteId = resolverCliente(intParam($_POST, 'cliente_id'), $v['cliente_nombre']);
        $id = enTransaccion(fn () => crearBono($clienteId, $v['fecha'], $importe, (int) round((float) $gastadas * 60), $v['albaran'], $v['notas'] ?: null));
        flash('success', 'Bono creado' . ($v['albaran'] ? ' con su albarán.' : '.'));
        redirect("bono.php?id=$id");
    }
}

$sinSelector = true;
$pageTitle = 'Nuevo bono de ' . horasMin(BONO_HORAS * 60);
require __DIR__ . '/../templates/header.php';
?>
<section class="card narrow">
  <form method="post" class="form" data-combo-form>
    <?= csrfField() ?>
    <div class="grid-2">
      <div class="field">
        <label for="cliente_nombre">Cliente</label>
        <div class="combo" data-combo="clientes" data-endpoint="api.php?accion=clientes">
          <input id="cliente_nombre" name="cliente_nombre" value="<?= e($v['cliente_nombre']) ?>" placeholder="Escribe para buscar…" autocomplete="off" required
                 role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="lista-clientes" <?= $v['cliente_nombre'] === '' ? 'autofocus' : '' ?>>
          <input type="hidden" name="cliente_id" value="<?= e((string) $v['cliente_id']) ?>">
          <ul class="combo-list" id="lista-clientes" role="listbox" hidden></ul>
        </div>
        <?php if (isset($errores['cliente'])): ?><small class="error"><?= e($errores['cliente']) ?></small><?php endif; ?>
      </div>
      <div class="field">
        <label for="fecha">Fecha</label>
        <input type="date" id="fecha" name="fecha" value="<?= e($v['fecha']) ?>" max="<?= date('Y-m-d') ?>" required>
        <?php if (isset($errores['fecha'])): ?><small class="error"><?= e($errores['fecha']) ?></small><?php endif; ?>
      </div>
      <div class="field">
        <label for="importe">Importe <span class="muted">(opcional)</span></label>
        <div class="input-suffix"><input id="importe" name="importe" value="<?= e($v['importe']) ?>" inputmode="decimal" placeholder="0,00"><span>€</span></div>
        <?php if (isset($errores['importe'])): ?><small class="error"><?= e($errores['importe']) ?></small><?php endif; ?>
      </div>
      <div class="field">
        <label for="gastadas">Horas ya gastadas <span class="muted">(opcional)</span></label>
        <div class="input-suffix"><input id="gastadas" name="gastadas" value="<?= e($v['gastadas']) ?>" inputmode="decimal" placeholder="0"><span>h</span></div>
        <small class="hint">Solo si el bono ya estaba empezado.</small>
        <?php if (isset($errores['gastadas'])): ?><small class="error"><?= e($errores['gastadas']) ?></small><?php endif; ?>
      </div>
    </div>
    <div class="field">
      <label for="notas">Notas</label>
      <textarea id="notas" name="notas" rows="2"><?= e($v['notas']) ?></textarea>
    </div>
    <label class="switch"><input type="checkbox" name="albaran" value="1" <?= $v['albaran'] ? 'checked' : '' ?>><span></span> Crear también su albarán</label>
    <div class="form-actions">
      <a href="bonos.php" class="btn btn-ghost">Cancelar</a>
      <button class="btn btn-primary"><?= icon('check') ?> Crear bono</button>
    </div>
  </form>
</section>
<?php require __DIR__ . '/../templates/footer.php';

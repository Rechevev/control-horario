<?php
/**
 * Proyectos de un cliente (solo admin, o el dueño si el cliente es personal): alta rápida desde la ficha del cliente,
 * edición de nombre / tarifa / estado y borrado si no tiene fichajes.
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

$editar = isset($_GET['id']);
$p = $editar
    ? (proyecto((int) (intParam($_GET, 'id') ?? 0)) ?? abort(404, 'El proyecto no existe.'))
    : ['cliente_id' => intParam($_POST, 'cliente_id'), 'nombre' => '', 'coste_hora' => null, 'activo' => 1];
$cli = $p['cliente_id'] ? cliente((int) $p['cliente_id']) : null;
if (!$cli) {
    abort(404, 'El cliente no existe.');
}
if ($cli['personal_de'] === null) {
    requireAdmin();
}
$volverA = 'cliente_form.php?id=' . (int) $cli['id'];
$errores = [];

if (isPost() && input('accion') === 'borrar' && $editar) {
    $usos = (int) query('SELECT COUNT(*) FROM fichajes WHERE proyecto_id = :p', [':p' => $p['id']])->fetchColumn();
    if ($usos > 0) {
        flash('warning', "No se puede eliminar: tiene $usos fichajes. Desactívalo para que no aparezca en el buscador.");
        redirect('proyecto_form.php?id=' . (int) $p['id']);
    }
    query('DELETE FROM proyectos WHERE id = :p', [':p' => $p['id']]);
    flash('success', 'Proyecto eliminado.');
    redirect($volverA);
}

if (isPost() && input('accion') !== 'borrar') {
    $p['nombre'] = preg_replace('/\s+/u', ' ', input('nombre'));
    $coste = parseDecimal(input('coste_hora'));
    if ($editar) {
        $p['activo'] = isset($_POST['activo']) ? 1 : 0;
    }
    if ($p['nombre'] === '' || mb_strlen($p['nombre']) > 190) {
        $errores['nombre'] = 'Indica el nombre del proyecto (máx. 190 caracteres).';
    } elseif (query('SELECT 1 FROM proyectos WHERE cliente_id = :c AND nombre = :n AND id <> :id',
        [':c' => $cli['id'], ':n' => $p['nombre'], ':id' => $p['id'] ?? 0])->fetchColumn()) {
        $errores['nombre'] = 'Este cliente ya tiene un proyecto con ese nombre.';
    }
    if ($coste === false) {
        $errores['coste_hora'] = 'Escribe un importe válido, por ejemplo 45,00.';
    } else {
        $p['coste_hora'] = $coste;
    }

    if (!$errores) {
        if ($editar) {
            query('UPDATE proyectos SET nombre = :n, coste_hora = :ch, activo = :a WHERE id = :id',
                [':n' => $p['nombre'], ':ch' => $p['coste_hora'], ':a' => $p['activo'], ':id' => $p['id']]);
            flash('success', 'Proyecto actualizado. Los fichajes ya registrados conservan su tarifa.');
        } else {
            query('INSERT INTO proyectos (cliente_id, nombre, coste_hora, creado_por) VALUES (:c, :n, :ch, :u)',
                [':c' => $cli['id'], ':n' => $p['nombre'], ':ch' => $p['coste_hora'], ':u' => currentUserId()]);
            flash('success', 'Proyecto añadido.');
        }
        redirect($volverA);
    }
    if (!$editar) {                       // alta rápida con error: se avisa en la ficha del cliente
        flash('danger', implode(' ', $errores));
        redirect($volverA);
    }
}

$total = $editar ? totalProyecto((int) $p['id']) : null;
$sinSelector = true;
$pageTitle = 'Proyecto · ' . $cli['nombre'];
require __DIR__ . '/../templates/header.php';
?>
<section class="card narrow">
  <?php if ($total): ?>
    <div class="project-total big">
      <?= icon('clock') ?><span>Total dedicado: <strong><?= e(duracion($total['segundos'])) ?></strong></span>
      <small class="muted"><?= (int) $total['fichajes'] ?> fichajes · <?= (int) $total['usuarios'] ?> usuario(s)</small>
    </div>
  <?php endif; ?>
  <form method="post" class="form">
    <?= csrfField() ?>
    <div class="field">
      <label for="nombre">Nombre del proyecto</label>
      <input id="nombre" name="nombre" value="<?= e($p['nombre']) ?>" maxlength="190" required>
      <?php if (isset($errores['nombre'])): ?><small class="error"><?= e($errores['nombre']) ?></small><?php endif; ?>
    </div>
    <div class="field">
      <label for="coste_hora">Coste por hora</label>
      <div class="input-suffix"><input id="coste_hora" name="coste_hora" value="<?= e(decimalInput($p['coste_hora'])) ?>" inputmode="decimal" placeholder="0,00"><span>€/h</span></div>
      <small class="hint">Se propone al fichar en este proyecto. Cambiarlo no altera los fichajes anteriores.</small>
      <?php if (isset($errores['coste_hora'])): ?><small class="error"><?= e($errores['coste_hora']) ?></small><?php endif; ?>
    </div>
    <label class="switch"><input type="checkbox" name="activo" value="1" <?= $p['activo'] ? 'checked' : '' ?>><span></span> Activo</label>
    <div class="form-actions">
      <a href="<?= e($volverA) ?>" class="btn btn-ghost">Volver</a>
      <button class="btn btn-primary">Guardar cambios</button>
    </div>
  </form>
  <form method="post" class="danger-zone" data-confirm="¿Eliminar el proyecto «<?= e($p['nombre']) ?>»?">
    <?= csrfField() ?>
    <input type="hidden" name="accion" value="borrar">
    <button class="btn btn-sm btn-ghost text-danger"><?= icon('trash') ?> Eliminar proyecto</button>
    <small class="hint">Solo si no tiene fichajes.</small>
  </form>
</section>
<?php require __DIR__ . '/../templates/footer.php';

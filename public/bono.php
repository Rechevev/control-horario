<?php
/**
 * Ficha de un bono: saldo y partes que ha ido descontando.
 * El saldo es común; del trabajo de otros técnicos, un usuario normal solo ve fecha y horas.
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

$b = bono((int) (intParam($_GET, 'id') ?? 0)) ?? abort(404, 'El bono no existe.');
$id = (int) $b['id'];
$errores = [];
$importeTxt = decimalInput($b['importe']);

if (isPost()) {
    requireAdmin();
    if (input('accion') === 'borrar') {
        if ($b['consumido'] > 0 || $b['albaran_facturado']) {
            flash('warning', 'No se puede eliminar: tiene partes o su albarán está facturado. Ciérralo para no descontarle más horas.');
            redirect("bono.php?id=$id");
        }
        enTransaccion(function () use ($id): void {
            query('DELETE FROM albaranes WHERE bono_id = :b AND facturado = 0', [':b' => $id]);
            query('DELETE FROM bonos WHERE id = :b', [':b' => $id]);
        });
        flash('success', 'Bono eliminado.');
        redirect('bonos.php');
    }
    $importeTxt = input('importe', $importeTxt);
    $b['notas'] = input('notas');
    $b['activo'] = isset($_POST['activo']) ? 1 : 0;
    $importe = parseDecimal($importeTxt);
    if ($importe === false) {
        $errores['importe'] = 'Escribe un importe válido, por ejemplo 350,00.';
    } else {
        enTransaccion(function () use ($id, $b, $importe): void {
            query('UPDATE bonos SET importe = :i, notas = :n, activo = :a WHERE id = :id',
                [':i' => $b['albaran_facturado'] ? $b['importe'] : $importe, ':n' => $b['notas'] ?: null, ':a' => $b['activo'], ':id' => $id]);
            query('UPDATE albaranes SET importe = :i WHERE bono_id = :id AND facturado = 0', [':i' => $importe, ':id' => $id]);
        });
        flash('success', 'Bono actualizado.');
        redirect("bono.php?id=$id");
    }
}

$partes = query(
    'SELECT bc.minutos, f.id, f.usuario_id, f.inicio, f.fin, f.descripcion, u.nombre AS tecnico, p.nombre AS proyecto
       FROM bono_consumos bc
       JOIN fichajes f ON f.id = bc.fichaje_id
       JOIN usuarios u ON u.id = f.usuario_id
  LEFT JOIN proyectos p ON p.id = f.proyecto_id
      WHERE bc.bono_id = :b ORDER BY f.inicio, f.id',
    [':b' => $id]
)->fetchAll();
$libre = saldoBono($b);
$usado = (int) $b['minutos'] - $libre;

$sinSelector = true;
$pageTitle = $b['codigo'];
require __DIR__ . '/../templates/header.php';
?>
<section class="card">
  <div class="card-head">
    <h3><?= e($b['cliente']) ?> <span class="muted">· <?= e($b['codigo']) ?> · <?= fecha($b['fecha'], 'd/m/Y') ?></span></h3>
    <div class="btn-row no-print">
      <?php if ($b['albaran_id']): ?><a href="albaran.php?id=<?= (int) $b['albaran_id'] ?>" class="btn btn-sm"><?= icon('file') ?> <?= e($b['albaran']) ?></a><?php endif; ?>
      <button type="button" class="btn btn-sm" data-print><?= icon('print') ?> Imprimir</button>
    </div>
  </div>
  <div class="saldo-grande">
    <div><small class="muted">Quedan</small><strong><?= e(horasMin($libre)) ?></strong></div>
    <div><small class="muted">Gastadas</small><strong><?= e(horasMin($usado)) ?></strong></div>
    <div><small class="muted">Total del bono</small><strong><?= e(horasMin($b['minutos'])) ?></strong></div>
  </div>
  <div class="saldo"><span class="bar"><span class="<?= $libre <= 0 ? 'agotado' : ($libre <= 120 ? 'bajo' : '') ?>" style="width: <?= min(100, round($usado / $b['minutos'] * 100)) ?>%"></span></span></div>
</section>

<section class="card">
  <div class="card-head"><h3>Partes descontados</h3></div>
  <?php if (!$partes && !$b['minutos_previos']): ?>
    <p class="muted small">Todavía no se ha descontado ninguna intervención.</p>
  <?php else: $resto = (int) $b['minutos']; ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Fecha</th><th>Técnico</th><th>Trabajo realizado</th><th class="right">Horas</th><th class="right">Quedan</th></tr></thead>
      <tbody>
        <?php if ($b['minutos_previos']): $resto -= (int) $b['minutos_previos']; ?>
          <tr><td colspan="3" class="muted">Gastadas antes de usar la aplicación</td>
            <td class="right nowrap"><?= e(horasMin($b['minutos_previos'])) ?></td><td class="right nowrap muted"><?= e(horasMin($resto)) ?></td></tr>
        <?php endif; ?>
        <?php foreach ($partes as $p): $resto -= (int) $p['minutos']; $ver = isAdmin() || (int) $p['usuario_id'] === currentUserId(); ?>
          <tr>
            <td class="nowrap"><strong><?= fecha($p['inicio'], 'd/m/Y') ?></strong><?php if ($ver): ?><div class="muted small"><?= fecha($p['inicio'], 'H:i') ?>–<?= $p['fin'] ? fecha($p['fin'], 'H:i') : 'en marcha' ?></div><?php endif; ?></td>
            <?php if ($ver): ?>
              <td><?= e($p['tecnico']) ?></td>
              <td><a href="fichaje_form.php?id=<?= (int) $p['id'] ?>" class="no-print"><?= e($p['proyecto'] ?? 'Ver fichaje') ?></a>
                <div class="parte-desc"><?= e($p['descripcion'] ?? '') ?></div></td>
            <?php else: ?>
              <td class="muted" colspan="2">Otro técnico</td>
            <?php endif; ?>
            <td class="right nowrap"><strong><?= e(horasMin($p['minutos'])) ?></strong></td>
            <td class="right nowrap muted"><?= e(horasMin($resto)) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<?php if (isAdmin()): ?>
<section class="card narrow no-print">
  <div class="card-head"><h3>Datos del bono</h3></div>
  <form method="post" class="form">
    <?= csrfField() ?>
    <div class="field">
      <label for="importe">Importe</label>
      <div class="input-suffix sm"><input id="importe" name="importe" value="<?= e($importeTxt) ?>" inputmode="decimal" placeholder="0,00" <?= $b['albaran_facturado'] ? 'disabled' : '' ?>><span>€</span></div>
      <?php if ($b['albaran_facturado']): ?><small class="hint">No se puede cambiar: el albarán está facturado.</small><?php endif; ?>
      <?php if (isset($errores['importe'])): ?><small class="error"><?= e($errores['importe']) ?></small><?php endif; ?>
    </div>
    <div class="field"><label for="notas">Notas</label><textarea id="notas" name="notas" rows="2"><?= e($b['notas']) ?></textarea></div>
    <label class="switch"><input type="checkbox" name="activo" value="1" <?= $b['activo'] ? 'checked' : '' ?>><span></span> Activo (se le descuentan horas)</label>
    <div class="form-actions"><button class="btn btn-primary">Guardar cambios</button></div>
  </form>
  <?php if (!$partes && !$b['albaran_facturado']): ?>
    <form method="post" class="danger-zone" data-confirm="¿Eliminar el bono <?= e($b['codigo']) ?><?= $b['albaran'] ? ' y su albarán ' . e($b['albaran']) : '' ?>?">
      <?= csrfField() ?>
      <input type="hidden" name="accion" value="borrar">
      <button class="btn btn-sm btn-ghost text-danger"><?= icon('trash') ?> Eliminar bono</button>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../templates/footer.php';

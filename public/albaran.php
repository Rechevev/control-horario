<?php
/** Albarán listo para imprimir o guardar como PDF desde el navegador. */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

$a = albaran((int) (intParam($_GET, 'id') ?? 0)) ?? abort(404, 'El albarán no existe.');

$sinSelector = true;
$pageTitle = $a['numero'];
require __DIR__ . '/../templates/header.php';
?>
<div class="btn-row no-print" style="margin-bottom: 16px">
  <button type="button" class="btn btn-primary" data-print><?= icon('print') ?> Imprimir o guardar PDF</button>
  <?php if ($a['bono_id']): ?><a href="bono.php?id=<?= (int) $a['bono_id'] ?>" class="btn"><?= icon('ticket') ?> Ver bono</a><?php endif; ?>
  <a href="albaranes.php" class="btn btn-ghost">Todos los albaranes</a>
</div>
<article class="card documento">
  <header class="doc-cab">
    <div>
      <h2><?= e(EMPRESA_NOMBRE ?: APP_NAME) ?></h2>
      <div class="muted small doc-emisor"><?= e(EMPRESA_DATOS) ?></div>
    </div>
    <div class="right"><span class="muted">Albarán</span><strong><?= e($a['numero']) ?></strong><span class="muted"><?= fecha($a['fecha'], 'd/m/Y') ?></span></div>
  </header>
  <div class="doc-cliente">
    <small class="muted">Cliente</small>
    <strong><?= e($a['cliente']) ?></strong>
    <span class="muted"><?= e(implode(' · ', array_filter([$a['nif'], $a['telefono'], $a['email']]))) ?></span>
  </div>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Concepto</th><th class="right">Horas</th><th class="right">Importe</th></tr></thead>
      <tbody><tr>
        <td><?= e($a['concepto']) ?></td>
        <td class="right nowrap"><?= $a['minutos'] ? e(horasMin($a['minutos'])) : '—' ?></td>
        <td class="right nowrap"><?= $a['importe'] !== null ? e(dinero($a['importe'])) : '—' ?></td>
      </tr></tbody>
    </table>
  </div>
  <?php if ($a['importe'] !== null): ?><p class="muted small right">Impuestos no incluidos.</p><?php endif; ?>
  <div class="doc-firma">Conforme del cliente</div>
</article>
<?php require __DIR__ . '/../templates/footer.php';

<?php
/** Albaranes de los bonos. Los ven todos; marcarlos como facturados es del admin. */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

if (isPost()) {
    requireAdmin();
    $valor = input('valor') === '1' ? 1 : 0;
    query(
        'UPDATE albaranes SET facturado = :v, facturado_en = IF(:v2 = 1, COALESCE(facturado_en, CURDATE()), NULL) WHERE id = :id',
        [':v' => $valor, ':v2' => $valor, ':id' => intParam($_POST, 'id') ?? 0]
    );
    flash('success', $valor ? 'Albarán marcado como facturado.' : 'Albarán marcado como pendiente.');
    redirect(destinoVolver(input('volver'), 'albaranes.php'));
}

$buscar = trim((string) ($_GET['q'] ?? ''));
$estado = in_array($_GET['estado'] ?? '', ['pendientes', 'facturados'], true) ? $_GET['estado'] : '';
$porPag = 30;
$where = ['pendientes' => 'a.facturado = 0', 'facturados' => 'a.facturado = 1'][$estado] ?? '1=1';
$params = [];
if ($buscar !== '') {
    $like = '%' . addcslashes($buscar, '%_\\') . '%';
    $where .= ' AND (c.nombre LIKE :q1 OR a.numero LIKE :q2)';
    $params += [':q1' => $like, ':q2' => $like];
}
$total        = (int) query("SELECT COUNT(*) FROM albaranes a JOIN clientes c ON c.id = a.cliente_id WHERE $where", $params)->fetchColumn();
$totalPaginas = max(1, (int) ceil($total / $porPag));
$pagina       = min(intParam($_GET, 'pagina') ?? 1, $totalPaginas);
$offset       = ($pagina - 1) * $porPag;
$filas = query(
    "SELECT a.*, c.nombre AS cliente FROM albaranes a JOIN clientes c ON c.id = a.cliente_id
      WHERE $where ORDER BY a.fecha DESC, a.id DESC LIMIT $porPag OFFSET $offset",
    $params
)->fetchAll();

$sinSelector = true;
$pageTitle = 'Albaranes';
require __DIR__ . '/../templates/header.php';
?>
<section class="card">
  <div class="card-head">
    <form method="get" class="search search-row">
      <input type="search" name="q" value="<?= e($buscar) ?>" placeholder="Buscar por cliente o número…">
      <select name="estado" data-autosubmit aria-label="Estado">
        <option value="">Todos</option>
        <option value="pendientes" <?= $estado === 'pendientes' ? 'selected' : '' ?>>Pendientes</option>
        <option value="facturados" <?= $estado === 'facturados' ? 'selected' : '' ?>>Facturados</option>
      </select>
    </form>
  </div>
  <?php if (!$filas): ?>
    <div class="empty-state"><?= icon('file') ?><p>No hay albaranes<?= $estado || $buscar !== '' ? ' con estos filtros' : '. Se crean con cada bono' ?>.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Número</th><th>Cliente</th><th>Concepto</th><th class="right">Importe</th><th>Facturado</th></tr></thead>
      <tbody>
      <?php foreach ($filas as $a): ?>
        <tr>
          <td class="nowrap"><a href="albaran.php?id=<?= (int) $a['id'] ?>"><strong><?= e($a['numero']) ?></strong></a><div class="muted small"><?= fecha($a['fecha'], 'd/m/Y') ?></div></td>
          <td><?= e($a['cliente']) ?></td>
          <td><?= e($a['concepto']) ?></td>
          <td class="right nowrap"><?= $a['importe'] !== null ? e(dinero($a['importe'])) : '<span class="muted">—</span>' ?></td>
          <td>
            <?php if (isAdmin()): ?>
            <form method="post">
              <?= csrfField() ?>
              <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
              <input type="hidden" name="valor" value="<?= $a['facturado'] ? '0' : '1' ?>">
              <input type="hidden" name="volver" value="<?= e(urlWith([])) ?>">
              <button class="badge-btn <?= $a['facturado'] ? 'badge-success' : 'badge-warning' ?>" title="Cambiar"><?= $a['facturado'] ? icon('check') . 'Facturado' : 'Pendiente' ?></button>
            </form>
            <?php else: ?>
              <span class="badge <?= $a['facturado'] ? 'badge-success' : 'badge-warning' ?>"><?= $a['facturado'] ? 'Facturado' : 'Pendiente' ?></span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php require __DIR__ . '/../templates/pagination.php'; ?>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../templates/footer.php';

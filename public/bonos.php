<?php
/**
 * Bonos de horas de los clientes, con su saldo. Son comunes a todos los técnicos.
 *   bonos.php?estado=abiertos|agotados|todos&cliente=5&q=texto
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

if (isPost() && input('accion') === 'actualizar' && fmActivo()) {
    try {
        $r = sincronizarTodo();
        flash('success', "Leído de FileMaker: {$r['bonos']} bonos y {$r['tarifas']} tarifas planas abiertos.");
        if ($r['sin']) {
            flash('warning', 'Clientes de FileMaker con bono o tarifa que no están vinculados con la aplicación (' . count($r['sin']) . '): '
                . implode(', ', array_slice($r['sin'], 0, 8)) . (count($r['sin']) > 8 ? '…' : '') . '. Se vinculan solos al elegirlos en el buscador; para los que ya tienes aquí con otro nombre, usa Clientes > Vincular con FileMaker.');
        }
    } catch (FileMakerError $ex) {
        flash('danger', $ex->getMessage());
    }
    redirect(destinoVolver(input('volver'), 'bonos.php'));
}

$buscar = trim((string) ($_GET['q'] ?? ''));
$estado = in_array($_GET['estado'] ?? '', ['agotados', 'todos'], true) ? $_GET['estado'] : 'abiertos';
$cli = ($cid = intParam($_GET, 'cliente')) ? cliente($cid) : null;
$porPag = 30;

$saldo = '(b.minutos - b.minutos_previos - ' . sqlConsumido('b') . ')';
$where = match ($estado) {
    'abiertos' => "b.activo = 1 AND $saldo > 0",
    'agotados' => "(b.activo = 0 OR $saldo <= 0)",
    default    => '1=1',
};
$where .= ' AND ' . sqlBonoValido('b');
$params = [];
if ($cli) {
    $where .= ' AND b.cliente_id = :c';
    $params[':c'] = $cli['id'];
}
if ($buscar !== '') {
    $like = '%' . addcslashes($buscar, '%_\\') . '%';
    $where .= ' AND (c.nombre LIKE :q1 OR b.codigo LIKE :q2)';
    $params += [':q1' => $like, ':q2' => $like];
}
$total        = (int) query("SELECT COUNT(*) FROM bonos b JOIN clientes c ON c.id = b.cliente_id WHERE $where", $params)->fetchColumn();
$totalPaginas = max(1, (int) ceil($total / $porPag));
$pagina       = min(intParam($_GET, 'pagina') ?? 1, $totalPaginas);
$offset       = ($pagina - 1) * $porPag;
$bonos = query(
    "SELECT b.*, " . sqlConsumido('b') . " AS consumido, c.nombre AS cliente,
            (SELECT COALESCE(SUM(y.minutos), 0) FROM bono_consumos y WHERE y.bono_id = b.id AND y.anotado = 0) AS por_anotar, a.id AS albaran_id, a.numero AS albaran, a.facturado
       FROM bonos b
       JOIN clientes c ON c.id = b.cliente_id
  LEFT JOIN albaranes a ON a.bono_id = b.id
      WHERE $where
      ORDER BY " . ($estado === 'abiertos' ? "$saldo, b.fecha" : 'b.fecha DESC, b.id DESC') . "
      LIMIT $porPag OFFSET $offset",
    $params
)->fetchAll();

$sinSelector = true;
$pageTitle = $cli ? 'Bonos de ' . $cli['nombre'] : 'Bonos de horas';
require __DIR__ . '/../templates/header.php';
?>
<section class="card">
  <div class="card-head">
    <form method="get" class="search search-row">
      <?php if ($cli): ?><input type="hidden" name="cliente" value="<?= (int) $cli['id'] ?>"><?php endif; ?>
      <input type="search" name="q" value="<?= e($buscar) ?>" placeholder="Buscar por cliente o código…">
      <select name="estado" data-autosubmit aria-label="Estado">
        <option value="abiertos">Con horas</option>
        <option value="agotados" <?= $estado === 'agotados' ? 'selected' : '' ?>>Agotados</option>
        <option value="todos" <?= $estado === 'todos' ? 'selected' : '' ?>>Todos</option>
      </select>
    </form>
    <?php if (fmActivo()): ?>
      <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="accion" value="actualizar">
        <input type="hidden" name="volver" value="<?= e(urlWith([])) ?>">
        <button class="btn btn-primary"><?= icon('repeat') ?> Actualizar desde FileMaker</button>
      </form>
    <?php else: ?><a href="bono_form.php<?= $cli ? '?cliente=' . (int) $cli['id'] : '' ?>" class="btn btn-primary"><?= icon('plus') ?> Nuevo bono</a><?php endif; ?>
  </div>
  <?php if ($cli): ?>
    <p class="filter-chip">Cliente: <strong><?= e($cli['nombre']) ?></strong> <a href="<?= e(urlWith(['cliente' => null, 'pagina' => null])) ?>" aria-label="Quitar filtro">&times;</a></p>
  <?php endif; ?>

  <?php if (!$bonos): ?>
    <div class="empty-state">
      <?= icon('ticket') ?>
      <p><?= $estado === 'abiertos' ? 'No hay bonos con horas disponibles.' : 'No hay bonos con estos filtros.' ?></p>
    </div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Bono</th><th>Cliente</th><th>Saldo</th><th class="right">Importe</th><?php if (!fmActivo()): ?><th>Albarán</th><?php endif; ?><th class="right">Acciones</th></tr></thead>
      <tbody>
      <?php foreach ($bonos as $b): $libre = saldoBono($b); $usado = (int) $b['minutos'] - $libre; ?>
        <tr class="<?= $b['activo'] ? '' : 'row-muted' ?>">
          <td class="nowrap"><a href="bono.php?id=<?= (int) $b['id'] ?>"><strong><?= e($b['codigo']) ?></strong></a>
            <div class="muted small"><?= fecha($b['fecha'], 'd/m/Y') ?></div></td>
          <td><?= e($b['cliente']) ?></td>
          <td>
            <div class="saldo">
              <span><strong><?= $libre > 0 ? 'Quedan ' . e(horasMin($libre)) : 'Agotado' ?></strong>
                <small class="muted">de <?= e(horasMin($b['minutos'])) ?></small>
                <?php if (!$b['activo']): ?><span class="badge">cerrado</span><?php endif; ?>
                <?php if (fmActivo() && $b['por_anotar'] > 0): ?><span class="badge badge-warning"><?= e(horasMin($b['por_anotar'])) ?> por anotar</span><?php endif; ?></span>
              <span class="bar"><span class="<?= $libre <= 0 ? 'agotado' : ($libre <= 120 ? 'bajo' : '') ?>" style="width: <?= min(100, round($usado / $b['minutos'] * 100)) ?>%"></span></span>
            </div>
          </td>
          <td class="right nowrap"><?= $b['importe'] !== null ? e(dinero($b['importe'])) : '<span class="muted">—</span>' ?></td>
          <?php if (!fmActivo()): ?><td class="nowrap"><?php if ($b['albaran_id']): ?><a href="albaran.php?id=<?= (int) $b['albaran_id'] ?>"><?= e($b['albaran']) ?></a>
            <div class="small muted"><?= $b['facturado'] ? 'facturado' : 'sin facturar' ?></div><?php else: ?><span class="muted">—</span><?php endif; ?></td><?php endif; ?>
          <td class="right actions"><a href="bono.php?id=<?= (int) $b['id'] ?>" class="icon-btn" title="Ver partes"><?= icon('list') ?></a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php require __DIR__ . '/../templates/pagination.php'; ?>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../templates/footer.php';

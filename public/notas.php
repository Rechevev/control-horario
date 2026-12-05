<?php
/**
 * MÓDULO DE EJEMPLO: listado con filtrado por propietario.
 * Copia este patrón para fichajes, cuentas, movimientos…
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

$buscar   = trim((string) ($_GET['q'] ?? ''));
$porPag   = 15;
$pagina   = intParam($_GET, 'pagina') ?? 1;

// 1) Filtro de propietario: SIEMPRE el primero del WHERE
[$where, $params] = ownerScope('n');

// 2) Filtros propios del módulo
if ($buscar !== '') {
    $where .= ' AND (n.titulo LIKE :q1 OR n.contenido LIKE :q2)';
    $params += [':q1' => "%$buscar%", ':q2' => "%$buscar%"];
}

$total        = (int) query("SELECT COUNT(*) FROM notas n WHERE $where", $params)->fetchColumn();
$totalPaginas = max(1, (int) ceil($total / $porPag));
$pagina       = min($pagina, $totalPaginas);
$offset       = ($pagina - 1) * $porPag;

$notas = query(
    "SELECT n.id, n.titulo, n.contenido, n.actualizado_en, u.nombre AS propietario
       FROM notas n
       JOIN usuarios u ON u.id = n.usuario_id
      WHERE $where
      ORDER BY n.actualizado_en DESC
      LIMIT $porPag OFFSET $offset",
    $params
)->fetchAll();

// El admin viendo "Todos" ve la columna Propietario
$verPropietario = isAdmin() && viewingUserId() === null;

$pageTitle = 'Notas';
require __DIR__ . '/../templates/header.php';
?>
<section class="card">
  <div class="card-head">
    <form method="get" class="search">
      <input type="search" name="q" value="<?= e($buscar) ?>" placeholder="Buscar en notas…">
    </form>
    <a href="nota_form.php" class="btn btn-primary"><?= icon('plus') ?> Nueva nota</a>
  </div>

  <?php if (!$notas): ?>
    <div class="empty-state">
      <?= icon('note') ?>
      <p><?= $buscar !== '' ? 'Ninguna nota coincide con la búsqueda.' : 'Todavía no hay notas.' ?></p>
      <a href="nota_form.php" class="btn btn-primary btn-sm">Crear la primera</a>
    </div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr>
          <th>Título</th>
          <?php if ($verPropietario): ?><th>Propietario</th><?php endif; ?>
          <th>Actualizada</th>
          <th class="right">Acciones</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($notas as $n): ?>
        <tr>
          <td>
            <strong><?= e($n['titulo']) ?></strong>
            <?php if ($n['contenido']): ?><div class="muted clamp"><?= e(mb_strimwidth($n['contenido'], 0, 90, '…')) ?></div><?php endif; ?>
          </td>
          <?php if ($verPropietario): ?>
            <td><span class="cell-user"><span class="avatar sm"><?= e(iniciales($n['propietario'])) ?></span><?= e($n['propietario']) ?></span></td>
          <?php endif; ?>
          <td class="muted nowrap"><?= fecha($n['actualizado_en']) ?></td>
          <td class="right actions">
            <a href="nota_form.php?id=<?= (int) $n['id'] ?>" class="icon-btn" title="Editar"><?= icon('edit') ?></a>
            <form method="post" action="nota_borrar.php" data-confirm="¿Eliminar la nota «<?= e($n['titulo']) ?>»?">
              <?= csrfField() ?>
              <input type="hidden" name="id" value="<?= (int) $n['id'] ?>">
              <button class="icon-btn danger" title="Eliminar"><?= icon('trash') ?></button>
            </form>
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

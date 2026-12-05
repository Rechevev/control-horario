<?php
require __DIR__ . '/../includes/bootstrap.php';
requireAdmin();

$buscar = trim((string) ($_GET['q'] ?? ''));
$sql    = 'SELECT id, nombre, email, rol, activo, ultimo_acceso, bloqueado_hasta FROM usuarios';
$params = [];
if ($buscar !== '') {
    $sql .= ' WHERE nombre LIKE :q1 OR email LIKE :q2';
    $params = [':q1' => "%$buscar%", ':q2' => "%$buscar%"];
}
$usuarios = query($sql . ' ORDER BY activo DESC, nombre', $params)->fetchAll();

$pageTitle = 'Usuarios';
$sinSelector = true;
require __DIR__ . '/../templates/header.php';
?>
<section class="card">
  <div class="card-head">
    <form method="get" class="search">
      <input type="search" name="q" value="<?= e($buscar) ?>" placeholder="Buscar por nombre o email…">
    </form>
    <a href="usuario_form.php" class="btn btn-primary"><?= icon('plus') ?> Nuevo usuario</a>
  </div>

  <?php if (!$usuarios): ?>
    <div class="empty-state"><p>No hay usuarios que coincidan.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Nombre</th><th>Email</th><th>Rol</th><th>Estado</th><th>Último acceso</th><th class="right">Acciones</th></tr></thead>
      <tbody>
      <?php foreach ($usuarios as $u): ?>
        <tr>
          <td><span class="cell-user"><span class="avatar sm"><?= e(iniciales($u['nombre'])) ?></span><?= e($u['nombre']) ?></span></td>
          <td class="muted"><?= e($u['email']) ?></td>
          <td><span class="badge <?= $u['rol'] === 'admin' ? 'badge-primary' : '' ?>"><?= $u['rol'] === 'admin' ? 'Admin' : 'Usuario' ?></span></td>
          <td>
            <?php if (!$u['activo']): ?><span class="badge badge-muted">Inactivo</span>
            <?php elseif ($u['bloqueado_hasta'] && strtotime($u['bloqueado_hasta']) > time()): ?><span class="badge badge-warning">Bloqueado</span>
            <?php else: ?><span class="badge badge-success">Activo</span><?php endif; ?>
          </td>
          <td class="muted"><?= fecha($u['ultimo_acceso']) ?></td>
          <td class="right actions">
            <a href="usuario_form.php?id=<?= (int) $u['id'] ?>" class="icon-btn" title="Editar"><?= icon('edit') ?></a>
            <?php if ((int) $u['id'] !== currentUserId()): ?>
              <form method="post" action="usuario_borrar.php" data-confirm="¿Eliminar a <?= e($u['nombre']) ?>? Esta acción no se puede deshacer.">
                <?= csrfField() ?>
                <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                <button class="icon-btn danger" title="Eliminar"><?= icon('trash') ?></button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<?php require __DIR__ . '/../templates/footer.php';

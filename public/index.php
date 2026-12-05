<?php
require __DIR__ . '/../includes/bootstrap.php';
$usuario = requireLogin();

[$where, $params] = ownerScope();
$totalNotas = (int) query("SELECT COUNT(*) FROM notas WHERE $where", $params)->fetchColumn();

$stats = ['notas' => $totalNotas];
if (isAdmin()) {
    $stats['usuarios'] = (int) query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
    $stats['activos']  = (int) query('SELECT COUNT(*) FROM usuarios WHERE activo = 1')->fetchColumn();
}

$pageTitle = 'Inicio';
require __DIR__ . '/../templates/header.php';
?>
<section class="hero">
  <div>
    <h2>Hola, <?= e(explode(' ', $usuario['nombre'])[0]) ?> 👋</h2>
    <p class="muted">
      <?= isAdmin()
        ? 'Tienes acceso de administrador: ves los datos de todos y puedes filtrar por persona con “Ver datos de”.'
        : 'Aquí solo verás y podrás modificar tus propios datos.' ?>
    </p>
  </div>
</section>

<section class="stats">
  <a class="stat" href="notas.php">
    <span class="stat-icon"><?= icon('note') ?></span>
    <span class="stat-body"><small>Notas <?= isAdmin() && viewingUserId() === null ? '(todas)' : '' ?></small><strong><?= $stats['notas'] ?></strong></span>
  </a>
  <?php if (isAdmin()): ?>
    <a class="stat" href="usuarios.php">
      <span class="stat-icon"><?= icon('users') ?></span>
      <span class="stat-body"><small>Usuarios</small><strong><?= $stats['usuarios'] ?></strong></span>
    </a>
    <div class="stat">
      <span class="stat-icon ok"><?= icon('shield') ?></span>
      <span class="stat-body"><small>Activos</small><strong><?= $stats['activos'] ?></strong></span>
    </div>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head"><h3>Modelo de permisos</h3></div>
  <ul class="checklist">
    <li><?= icon('shield') ?> Todos los datos tienen propietario (<code>usuario_id</code>).</li>
    <li><?= icon('shield') ?> Un usuario solo ve y modifica lo suyo; el administrador, todo.</li>
    <li><?= icon('shield') ?> Se valida en el servidor en cada operación, aunque se manipule la URL o el formulario.</li>
  </ul>
</section>
<?php require __DIR__ . '/../templates/footer.php';

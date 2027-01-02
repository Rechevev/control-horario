<?php
/** @var string $pageTitle */
$__u = currentUser();
$__vista = viewingUserId();
// Las páginas que no muestran datos con propietario ponen $sinSelector = true antes del header
$__selector = empty($sinSelector);
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e(($pageTitle ?? '') ? $pageTitle . ' · ' . APP_NAME : APP_NAME) ?></title>
  <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . "/../public/assets/css/app.css") ?>">
  <script src="assets/js/app.js?v=<?= filemtime(__DIR__ . "/../public/assets/js/app.js") ?>" defer></script>
</head>
<body>
<?php if ($__u): ?>
<div class="app">
  <aside class="sidebar" id="sidebar">
    <a href="index.php" class="brand">
      <span class="brand-logo"><?= e(iniciales(APP_NAME)) ?></span>
      <span class="brand-name"><?= e(APP_NAME) ?></span>
    </a>

    <nav class="nav">
      <span class="nav-section">General</span>
      <a href="index.php" class="<?= navActive('index.php') ?>"><?= icon('home') ?>Inicio</a>
      <a href="temporizador.php" class="<?= navActive('temporizador.php') ?>"><?= icon('clock') ?>Temporizador
        <?php if (($__activos = count(temporizadoresActivos((int) $__u['id']))) > 0): ?><small class="tag tag-live" title="Temporizadores en marcha"><?= $__activos ?></small><?php endif; ?></a>
      <a href="fichajes.php" class="<?= navActive('fichajes.php', 'fichaje_form.php', 'fichaje_cierre.php') ?>"><?= icon('list') ?>Fichajes</a>
      <a href="clientes.php" class="<?= navActive('clientes.php', 'cliente_form.php', 'clientes_sincronizar.php', 'proyecto_form.php') ?>"><?= icon('building') ?>Clientes</a>

      <span class="nav-section">Contratos</span>
      <a href="bonos.php" class="<?= navActive('bonos.php', 'bono.php', 'bono_form.php') ?>"><?= icon('ticket') ?>Bonos de horas</a>
      <a href="tarifas_planas.php" class="<?= navActive('tarifas_planas.php') ?>"><?= icon('repeat') ?>Tarifas planas</a>
      <?php if (!fmActivo()): ?><a href="albaranes.php" class="<?= navActive('albaranes.php', 'albaran.php') ?>"><?= icon('file') ?>Albaranes</a><?php endif; ?>

      <?php if (isAdmin()): ?>
        <span class="nav-section">Administración</span>
        <?php if (!fmActivo()): ?><a href="clientes_importar.php" class="<?= navActive('clientes_importar.php') ?>"><?= icon('upload') ?>Importar clientes</a><?php endif; ?>
        <a href="usuarios.php" class="<?= navActive('usuarios.php', 'usuario_form.php') ?>"><?= icon('users') ?>Usuarios</a>
      <?php endif; ?>
    </nav>

    <div class="sidebar-foot">
      <a href="perfil.php" class="user-chip <?= navActive('perfil.php') ?>">
        <span class="avatar"><?= e(iniciales($__u['nombre'])) ?></span>
        <span class="user-meta">
          <strong><?= e($__u['nombre']) ?></strong>
          <small><?= $__u['rol'] === 'admin' ? 'Administrador' : 'Usuario' ?></small>
        </span>
      </a>
      <form method="post" action="logout.php">
        <?= csrfField() ?>
        <button class="icon-btn" title="Cerrar sesión" aria-label="Cerrar sesión"><?= icon('logout') ?></button>
      </form>
    </div>
  </aside>
  <div class="sidebar-backdrop" data-sidebar-close></div>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-btn" data-sidebar-toggle aria-label="Menú"><?= icon('menu') ?></button>
      <h1 class="page-title"><?= e($pageTitle ?? '') ?></h1>
      <div class="topbar-actions">
        <?= $__selector ? ownerSelector() : '' ?>
      </div>
    </header>

    <?php if (fmPruebas()): ?>
      <div class="viewing-banner"><?= icon('eye') ?><span><strong>Modo de pruebas:</strong> usa las copias de FileMaker y una copia de tus fichajes. Lo que hagas aquí no llega a los datos reales.</span></div>
    <?php endif; ?>
    <?php if ($__selector && isAdmin() && $__vista !== null): ?>
      <div class="viewing-banner">
        <?= icon('eye') ?><span>Estás viendo los datos de <strong><?= e(userOptions(false)[$__vista] ?? '—') ?></strong></span>
        <a href="<?= e(urlWith(['ver' => 'todos'])) ?>">Ver todos</a>
      </div>
    <?php endif; ?>

    <main class="content">
      <?php foreach (takeFlashes() as [$__tipo, $__msg]): ?>
        <div class="alert alert-<?= e($__tipo) ?>" data-dismissable><?= e($__msg) ?><button class="alert-close" aria-label="Cerrar">&times;</button></div>
      <?php endforeach; ?>
<?php else: ?>
<div class="auth-wrap">
<?php endif; ?>

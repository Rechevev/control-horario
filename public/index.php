<?php
require __DIR__ . '/../includes/bootstrap.php';
$usuario = requireLogin();

$seg = sqlSegundos('f');
$fac = sqlAFacturar('f');
[$where, $params] = ownerScope('f');
$where .= ' AND f.personal = 0';          // lo personal va aparte

$lunes = date('Y-m-d', strtotime('monday this week'));
$hoy   = date('Y-m-d');
$res = query(
    "SELECT COALESCE(SUM(IF(f.inicio >= :hoy, $seg, 0)), 0) AS hoy,
            COALESCE(SUM(IF(f.inicio >= :lunes, $seg, 0)), 0) AS semana,
            COALESCE(SUM(IF(f.inicio >= :mes, $seg, 0)), 0) AS mes,
            COALESCE(SUM(IF(f.facturado = 0, $fac / 3600 * f.coste_hora, 0)), 0) AS pendiente
       FROM fichajes f WHERE $where",
    $params + [':hoy' => $hoy, ':lunes' => $lunes, ':mes' => date('Y-m-01')]
)->fetch();

$personalMes = (int) query("SELECT COALESCE(SUM($seg), 0) FROM fichajes f WHERE f.usuario_id = :u AND f.personal = 1 AND f.inicio >= :mes",
    [':u' => $usuario['id'], ':mes' => date('Y-m-01')])->fetchColumn();
$activos = temporizadoresActivos((int) $usuario['id']);
$albPend = query('SELECT COUNT(*) AS n, COALESCE(SUM(importe), 0) AS importe FROM albaranes WHERE facturado = 0')->fetch();

// Clientes con más horas este mes (según la propiedad)
$topClientes = query(
    "SELECT c.id, c.nombre, SUM($seg) AS segundos
       FROM fichajes f JOIN clientes c ON c.id = f.cliente_id
      WHERE $where AND f.inicio >= :mes
      GROUP BY c.id, c.nombre ORDER BY segundos DESC LIMIT 6",
    $params + [':mes' => date('Y-m-01')]
)->fetchAll();
$maxTop = $topClientes ? max(array_column($topClientes, 'segundos')) : 1;

// Admin viendo a todos: horas de cada usuario esta semana
$porUsuario = isAdmin() && viewingUserId() === null ? query(
    "SELECT u.id, u.nombre,
            COALESCE(SUM(IF(f.inicio >= :hoy, $seg, 0)), 0) AS hoy,
            COALESCE(SUM($seg), 0) AS semana,
            SUM(f.id IS NOT NULL AND f.fin IS NULL) AS activos
       FROM usuarios u
  LEFT JOIN fichajes f ON f.usuario_id = u.id AND f.personal = 0 AND f.inicio >= :lunes
      WHERE u.activo = 1
      GROUP BY u.id, u.nombre ORDER BY semana DESC, u.nombre",
    [':hoy' => $hoy, ':lunes' => $lunes]
)->fetchAll() : [];

$pageTitle = 'Inicio';
require __DIR__ . '/../templates/header.php';
?>
<section class="hero hero-row">
  <div>
    <h2>Hola, <?= e(explode(' ', $usuario['nombre'])[0]) ?> 👋</h2>
    <p class="muted"><?= $activos ? 'Tienes ' . count($activos) . ' temporizador' . (count($activos) > 1 ? 'es' : '') . ' en marcha.' : 'No tienes ningún temporizador en marcha.' ?></p>
  </div>
  <a href="temporizador.php<?= $activos ? '' : '?nuevo=1' ?>" class="btn <?= $activos ? 'btn-stop' : 'btn-start' ?> btn-lg">
    <?= $activos ? icon('clock') . 'Ver temporizador' : icon('play') . 'Empezar a fichar' ?>
  </a>
</section>

<section class="stats">
  <a class="stat" href="fichajes.php?desde=<?= e($hoy) ?>&hasta=<?= e($hoy) ?>">
    <span class="stat-icon"><?= icon('clock') ?></span>
    <span class="stat-body"><small>Hoy</small><strong><?= e(duracion($res['hoy'])) ?></strong></span>
  </a>
  <a class="stat" href="fichajes.php?desde=<?= e($lunes) ?>">
    <span class="stat-icon"><?= icon('calendar') ?></span>
    <span class="stat-body"><small>Esta semana</small><strong><?= e(duracion($res['semana'])) ?></strong></span>
  </a>
  <a class="stat" href="fichajes.php">
    <span class="stat-icon"><?= icon('list') ?></span>
    <span class="stat-body"><small>Este mes</small><strong><?= e(duracion($res['mes'])) ?></strong></span>
  </a>
  <a class="stat" href="fichajes.php?facturado=no&desde=">
    <span class="stat-icon warn"><?= icon('euro') ?></span>
    <span class="stat-body"><small>Pendiente de facturar</small><strong><?= e(dinero($res['pendiente'])) ?></strong></span>
  </a>
  <?php if ($personalMes > 0): ?>
  <a class="stat" href="fichajes.php?ambito=personal">
    <span class="stat-icon ok"><?= icon('home') ?></span>
    <span class="stat-body"><small>Personal este mes</small><strong><?= e(duracion($personalMes)) ?></strong><small>Solo lo ves tú</small></span>
  </a>
  <?php endif; ?>
  <?php if ($albPend['n'] > 0 && !fmActivo()): ?>
  <a class="stat" href="albaranes.php?estado=pendientes">
    <span class="stat-icon warn"><?= icon('file') ?></span>
    <span class="stat-body"><small>Albaranes sin facturar</small><strong><?= (int) $albPend['n'] ?></strong><small><?= e(dinero($albPend['importe'])) ?></small></span>
  </a>
  <?php endif; ?>
</section>

<div class="grid-2">
  <section class="card">
    <div class="card-head"><h3>Clientes este mes</h3><a href="clientes.php" class="small">Ver clientes</a></div>
    <?php if (!$topClientes): ?>
      <p class="muted small">Sin horas registradas este mes.</p>
    <?php else: ?>
      <ul class="bars">
        <?php foreach ($topClientes as $t): ?>
          <li>
            <a href="fichajes.php?cliente=<?= (int) $t['id'] ?>"><?= e($t['nombre']) ?></a>
            <span class="bar"><span style="width: <?= max(3, round($t['segundos'] / $maxTop * 100)) ?>%"></span></span>
            <span class="nowrap muted"><?= e(duracion($t['segundos'])) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <?php if ($porUsuario): ?>
  <section class="card">
    <div class="card-head"><h3>Equipo esta semana</h3></div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Usuario</th><th class="right">Hoy</th><th class="right">Semana</th></tr></thead>
        <tbody>
          <?php foreach ($porUsuario as $pu): ?>
            <tr>
              <td><a class="cell-user" href="fichajes.php?ver=<?= (int) $pu['id'] ?>&desde=<?= e($lunes) ?>"><span class="avatar sm"><?= e(iniciales($pu['nombre'])) ?></span><?= e($pu['nombre']) ?></a>
                <?php if ($pu['activos'] > 0): ?><span class="badge badge-live">fichando</span><?php endif; ?></td>
              <td class="right nowrap"><?= e(duracion($pu['hoy'])) ?></td>
              <td class="right nowrap"><strong><?= e(duracion($pu['semana'])) ?></strong></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
  <?php else: ?>
  <section class="card">
    <div class="card-head"><h3>Accesos rápidos</h3></div>
    <ul class="checklist">
      <li><?= icon('calendar') ?> <a href="exportar_ics.php?fecha=<?= e($hoy) ?>">Exportar el trabajo de hoy a Outlook (.ics)</a></li>
      <li><?= icon('plus') ?> <a href="fichaje_form.php">Añadir un fichaje a mano</a></li>
      <li><?= icon('download') ?> <a href="fichajes.php">Exportar fichajes a CSV para facturar</a></li>
    </ul>
  </section>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/../templates/footer.php';

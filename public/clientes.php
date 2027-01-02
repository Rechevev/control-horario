<?php
/**
 * Catálogo de clientes (compartido). Las horas mostradas respetan la propiedad:
 * el usuario ve sus horas; el admin, las de todos o las de "Ver datos de".
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

// Eliminar clientes locales: los personales, su dueño; los laborales, el admin y sincronizando antes con FileMaker
if (isPost() && input('accion') === 'eliminar_locales') {
    $personal = input('ambito') === 'personal';
    if (!$personal) {
        requireAdmin();
        if (!fmActivo()) {
            abort(404);
        }
    }
    try {
        // Primero se sincroniza: si FileMaker no responde no se borra nada, y los que ya están allí se unen en vez de perderse
        $r = $personal ? null : sincronizarClientes();
        [$n, $quedan] = eliminarClientesLocales($personal);
        flash('success', ($n === 1 ? '1 cliente local eliminado' : "$n clientes locales eliminados")
            . ($r ? '. Sincronizado con FileMaker: ' . ($r['nuevos'] === 1 ? '1 cliente nuevo' : "{$r['nuevos']} clientes nuevos") : '') . '.');
        $quedan && flash('warning', ($quedan === 1 ? 'Se conserva 1 cliente local' : "Se conservan $quedan clientes locales") . ' para no perder sus fichajes, proyectos o bonos.'
            . ($personal ? '' : ' Si ya están en FileMaker con otro nombre, júntalos en «Sincronizar con FileMaker».'));
    } catch (FileMakerError $ex) {
        flash('danger', 'No se ha eliminado ningún cliente. ' . $ex->getMessage());
    }
    redirect('clientes.php' . ($personal ? '?ambito=personal' : ''));
}

$buscar = trim((string) ($_GET['q'] ?? ''));
$estado = isAdmin() && in_array($_GET['estado'] ?? '', ['inactivos', 'todos'], true) ? $_GET['estado'] : 'activos';
$personal = ($_GET['ambito'] ?? '') === 'personal';
$porPag = 30;

$where = sqlClienteAmbito($personal, 'c');
$params = [];
if ($estado === 'activos') {
    $where .= ' AND c.activo = 1';
} elseif ($estado === 'inactivos') {
    $where .= ' AND c.activo = 0';
}
if ($buscar !== '') {
    $like = '%' . addcslashes($buscar, '%_\\') . '%';
    $where .= ' AND (c.nombre LIKE :q1 OR c.nif LIKE :q2 OR c.email LIKE :q3)';
    $params += [':q1' => $like, ':q2' => $like, ':q3' => $like];
}

$total        = (int) query("SELECT COUNT(*) FROM clientes c WHERE $where", $params)->fetchColumn();
$totalPaginas = max(1, (int) ceil($total / $porPag));
$pagina       = min(intParam($_GET, 'pagina') ?? 1, $totalPaginas);
$offset       = ($pagina - 1) * $porPag;

// Horas por cliente filtradas por propietario (ownerScope dentro de la subconsulta)
[$own, $ownParams] = ownerScope('f');
$seg = sqlSegundos('f');
$clientes = query(
    "SELECT c.*, " . sqlTipoSugerido('c') . " AS tipo_sugerido, " . sqlSaldoCliente('c') . " AS saldo,
            (SELECT COUNT(*) FROM bonos n WHERE n.cliente_id = c.id AND n.activo = 1 AND " . sqlBonoValido('n') . ") AS bonos,
            COALESCE(h.segundos, 0) AS segundos, h.ultimo,
            (SELECT COUNT(*) FROM proyectos p WHERE p.cliente_id = c.id AND p.activo = 1) AS proyectos
       FROM clientes c
  LEFT JOIN (SELECT f.cliente_id, SUM($seg) AS segundos, MAX(f.inicio) AS ultimo
               FROM fichajes f WHERE $own GROUP BY f.cliente_id) h ON h.cliente_id = c.id
      WHERE $where
      ORDER BY c.nombre
      LIMIT $porPag OFFSET $offset",
    $params + $ownParams
)->fetchAll();

$sueltos = fmActivo() ? count(clientesSinVincular()) : 0;
$etiquetaHoras = !isAdmin() ? 'Mis horas' : (viewingUserId() === null ? 'Horas (todos)' : 'Horas');
$pageTitle = 'Clientes';
require __DIR__ . '/../templates/header.php';
?>
<section class="card">
  <div class="card-head">
    <form method="get" class="search search-row">
      <select name="ambito" data-autosubmit aria-label="Ámbito"><option value="laboral">Laborales</option><option value="personal" <?= $personal ? 'selected' : '' ?>>Personales</option></select>
      <input type="search" name="q" value="<?= e($buscar) ?>" placeholder="Buscar por nombre, NIF o email…">
      <?php if (isAdmin()): ?>
        <select name="estado" data-autosubmit aria-label="Estado">
          <option value="activos">Activos</option>
          <option value="inactivos" <?= $estado === 'inactivos' ? 'selected' : '' ?>>Inactivos</option>
          <option value="todos" <?= $estado === 'todos' ? 'selected' : '' ?>>Todos</option>
        </select>
      <?php endif; ?>
    </form>
    <div class="btn-row">
      <?php if ($personal || (fmActivo() && isAdmin())): ?>
        <form method="post" data-confirm="<?= $personal ? '¿Eliminar tus clientes personales que no tengan fichajes ni proyectos?' : '¿Eliminar los clientes que solo están en la aplicación y sincronizar con FileMaker? Los que tengan fichajes, proyectos o bonos se conservan.' ?> No se puede deshacer.">
          <?= csrfField() ?>
          <input type="hidden" name="accion" value="eliminar_locales"><input type="hidden" name="ambito" value="<?= $personal ? 'personal' : 'laboral' ?>">
          <button class="btn btn-ghost text-danger"><?= icon('trash') ?> Eliminar clientes locales</button>
        </form>
      <?php endif; ?>
      <?php if (fmActivo() && !$personal): ?>
        <a href="clientes_sincronizar.php" class="btn"><?= icon('repeat') ?> Sincronizar con FileMaker<?= $sueltos ? " ($sueltos)" : '' ?></a>
      <?php elseif (isAdmin() && !$personal): ?><a href="clientes_importar.php" class="btn"><?= icon('upload') ?> Importar</a><?php endif; ?>
      <a href="cliente_form.php<?= $personal ? '?ambito=personal' : '' ?>" class="btn btn-primary"><?= icon('plus') ?> Nuevo cliente</a>
    </div>
  </div>

  <?php if (!$clientes): ?>
    <div class="empty-state">
      <?= icon('building') ?>
      <p><?= $buscar !== '' ? 'Ningún cliente coincide con la búsqueda.' : ($personal ? 'No tienes clientes personales.' : 'Todavía no hay clientes.') ?></p>
      <?php if (fmActivo() && !$personal): ?><a href="clientes_sincronizar.php" class="btn btn-primary btn-sm">Traerlos de FileMaker</a>
      <?php elseif (isAdmin() && !$personal): ?><a href="clientes_importar.php" class="btn btn-primary btn-sm">Importar desde Excel o CSV</a><?php endif; ?>
    </div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr>
          <th>Cliente</th>
          <th>Contacto</th>
          <th class="right">Proyectos</th>
          <th class="right"><?= e($etiquetaHoras) ?></th>
          <th>Último fichaje</th>
          <th class="right">Acciones</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($clientes as $c): ?>
        <tr class="<?= $c['activo'] ? '' : 'row-muted' ?>">
          <td>
            <strong><?= e($c['nombre']) ?></strong>
            <?php if (!$c['activo']): ?><span class="badge">inactivo</span><?php endif; ?>
            <?php if ($c['tipo_sugerido'] === 'tarifa_plana'): ?><?= badgeTipo('tarifa_plana') ?><?php endif; ?>
            <?php if ($c['bonos'] > 0): ?><a class="badge badge-primary" href="bonos.php?cliente=<?= (int) $c['id'] ?>&estado=todos"><?= $c['saldo'] > 0 ? 'Bono: ' . e(horasMin($c['saldo'])) : 'Bono agotado' ?></a><?php endif; ?>
            <?php if (fmActivo() && !$personal && $c['fm_id'] === null && $c['activo']): ?><a class="badge badge-warning" href="clientes_sincronizar.php?id=<?= (int) $c['id'] ?>">falta en FileMaker</a><?php endif; ?>
            <?php if ($c['nif']): ?><div class="muted small"><?= e($c['nif']) ?></div><?php endif; ?>
          </td>
          <td class="small">
            <?php if ($c['email']): ?><div><a href="mailto:<?= e($c['email']) ?>"><?= e($c['email']) ?></a></div><?php endif; ?>
            <?php if ($c['telefono']): ?><div class="muted"><?= e($c['telefono']) ?></div><?php endif; ?>
            <?php if (!$c['email'] && !$c['telefono']): ?><span class="muted">—</span><?php endif; ?>
          </td>
          <td class="right"><?= (int) $c['proyectos'] ?></td>
          <td class="right nowrap"><?= $c['segundos'] > 0 ? e(duracion($c['segundos'])) : '<span class="muted">—</span>' ?></td>
          <td class="muted nowrap"><?= $c['ultimo'] ? fecha($c['ultimo'], 'd/m/Y') : '—' ?></td>
          <td class="right actions">
            <a href="fichajes.php?cliente=<?= (int) $c['id'] ?>&desde=" class="icon-btn" title="Ver fichajes"><?= icon('list') ?></a>
            <?php if (isAdmin() || $personal): ?>
              <a href="cliente_form.php?id=<?= (int) $c['id'] ?>" class="icon-btn" title="Editar y proyectos"><?= icon('edit') ?></a>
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

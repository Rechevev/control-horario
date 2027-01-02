<?php
/**
 * Listado de fichajes con filtros, totales, marcado de facturado y exportación.
 * El usuario ve los suyos; el admin, los de todos o los de "Ver datos de".
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

[$where, $params, $flt] = filtrosFichajes();
$seg = sqlSegundos('f');
$fac = sqlFacturable($seg);
$aFac = sqlAFacturar('f');

$tot = query(
    "SELECT COUNT(*) AS n,
            COALESCE(SUM($seg), 0) AS segundos,
            COALESCE(SUM(IF(f.tipo = 'garantia', $fac, 0)), 0) AS seg_garantia,
            COALESCE(SUM(IF(f.tipo = 'tarifa_plana', $fac, 0)), 0) AS seg_plana,
            COALESCE(SUM(" . sqlMinutosBono('f') . "), 0) * 60 AS seg_bono,
            COALESCE(SUM($aFac), 0) AS seg_fact,
            COALESCE(SUM($aFac / 3600 * f.coste_hora), 0) AS importe,
            COALESCE(SUM(IF(f.facturado = 0, $aFac, 0)), 0) AS seg_pend,
            COALESCE(SUM(IF(f.facturado = 0, $aFac / 3600 * f.coste_hora, 0)), 0) AS imp_pend
     " . SQL_FICHAJES_FROM . " WHERE $where",
    $params
)->fetch();

$porPag       = 25;
$total        = (int) $tot['n'];
$totalPaginas = max(1, (int) ceil($total / $porPag));
$pagina       = min(intParam($_GET, 'pagina') ?? 1, $totalPaginas);
$offset       = ($pagina - 1) * $porPag;

$filas = query(
    "SELECT f.id, f.inicio, f.fin, f.motivo, f.descripcion, f.coste_hora, f.facturado, f.tipo, f.exceso_aparte, f.con_parte, f.personal, f.por_cerrar, c.fm_id,
            c.nombre AS cliente, p.nombre AS proyecto, u.nombre AS propietario,
            " . sqlMinutosBono('f') . " AS min_bono,
            (SELECT l.numero FROM fm_lineas l WHERE l.fichaje_id = f.id AND l.bono_id = 0 AND l.estado = 'hecha') AS num_fm," . (fmEscribe() ? sqlPorAnotar('f') : '0') . " AS por_anotar,
            $seg AS segundos
     " . SQL_FICHAJES_FROM . "
      WHERE $where
      ORDER BY f.inicio DESC
      LIMIT $porPag OFFSET $offset",
    $params
)->fetchAll();

$verPropietario = isAdmin() && viewingUserId() === null;
$clienteSel = $flt['cliente'] ? cliente($flt['cliente']) : null;
$volver = urlWith([]);

$pageTitle = 'Fichajes';
require __DIR__ . '/../templates/header.php';
?>
<section class="stats stats-anchas">
  <div class="stat">
    <span class="stat-icon"><?= icon('clock') ?></span>
    <span class="stat-body"><small>Horas en el periodo</small><strong><?= e(duracion($tot['segundos'])) ?></strong>
      <small class="desglose" <?= $flt['ambito'] === 'personal' ? 'hidden' : '' ?>><?= e(implode(' · ', array_filter([
          horasMin($tot['seg_fact'] / 60) . ' a facturar',
          $tot['seg_bono'] > 0 ? horasMin($tot['seg_bono'] / 60) . ' de bono' : '',
          $tot['seg_plana'] > 0 ? horasMin($tot['seg_plana'] / 60) . ' en tarifa plana' : '',
          $tot['seg_garantia'] > 0 ? horasMin($tot['seg_garantia'] / 60) . ' en garantía' : '',
      ]))) ?></small></span>
  </div>
  <div class="stat">
    <span class="stat-icon ok"><?= icon('euro') ?></span>
    <span class="stat-body"><small>Importe</small><strong><?= e(dinero($tot['importe'])) ?></strong></span>
  </div>
  <div class="stat">
    <span class="stat-icon warn"><?= icon('euro') ?></span>
    <span class="stat-body"><small>Pendiente de facturar</small><strong><?= e(dinero($tot['imp_pend'])) ?></strong><small><?= e(duracion($tot['seg_pend'])) ?></small></span>
  </div>
</section>

<section class="card">
  <form method="get" class="filters">
    <div class="field"><label for="desde">Desde</label><input type="date" id="desde" name="desde" value="<?= e($flt['desde']) ?>"></div>
    <div class="field"><label for="hasta">Hasta</label><input type="date" id="hasta" name="hasta" value="<?= e($flt['hasta']) ?>"></div>
    <div class="field">
      <label for="ambito">Ámbito</label>
      <select id="ambito" name="ambito">
        <?php foreach (['laboral' => 'Laboral', 'personal' => 'Personal', 'todos' => 'Todos'] as $k => $nombre): ?><option value="<?= $k ?>" <?= $flt['ambito'] === $k ? 'selected' : '' ?>><?= $nombre ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label for="facturado">Facturado</label>
      <select id="facturado" name="facturado">
        <option value="">Todos</option>
        <option value="no" <?= $flt['facturado'] === 'no' ? 'selected' : '' ?>>Pendientes</option>
        <option value="si" <?= $flt['facturado'] === 'si' ? 'selected' : '' ?>>Facturados</option>
      </select>
    </div>
    <div class="field">
      <label for="tipo">Tipo</label>
      <select id="tipo" name="tipo">
        <option value="">Todos</option>
        <option value="facturable" <?= $flt['tipo'] === 'facturable' ? 'selected' : '' ?>>Facturable</option>
        <option value="garantia" <?= $flt['tipo'] === 'garantia' ? 'selected' : '' ?>>Garantía</option>
      </select>
    </div>
    <div class="field">
      <label for="destino">Destino</label>
      <select id="destino" name="destino">
        <option value="">Todos</option>
        <?php foreach (DESTINOS_FICHAJE as $k => $nombre): ?><option value="<?= e($k) ?>" <?= $flt['destino'] === $k ? 'selected' : '' ?>><?= e($nombre) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field grow"><label for="q">Buscar</label><input type="search" id="q" name="q" value="<?= e($flt['q']) ?>" placeholder="Cliente, proyecto o descripción…"></div>
    <?php if ($clienteSel): ?><input type="hidden" name="cliente" value="<?= (int) $clienteSel['id'] ?>"><?php endif; ?>
    <div class="filters-actions">
      <button class="btn btn-primary">Filtrar</button>
      <a href="fichajes.php" class="btn btn-ghost">Limpiar</a>
    </div>
  </form>
  <?php if ($clienteSel): ?>
    <p class="filter-chip">Cliente: <strong><?= e($clienteSel['nombre']) ?></strong> <a href="<?= e(urlWith(['cliente' => null])) ?>" aria-label="Quitar filtro">&times;</a></p>
  <?php endif; ?>
</section>

<section class="card">
  <div class="card-head">
    <h3><?= $total ?> fichaje<?= $total === 1 ? '' : 's' ?></h3>
    <div class="btn-row">
      <form method="get" action="exportar_ics.php" class="ics-form" title="Descarga un .ics con el trabajo de ese día para Outlook (con recordatorio para lo pendiente de facturar)">
        <input type="hidden" name="ambito" value="<?= e($flt['ambito']) ?>">
        <input type="date" name="fecha" value="<?= e($flt['hasta'] ?? date('Y-m-d')) ?>" aria-label="Día a exportar">
        <button class="btn btn-sm"><?= icon('calendar') ?> Outlook</button>
      </form>
      <a href="<?= e('exportar_csv.php?' . http_build_query(array_diff_key($_GET, ['pagina' => 1]))) ?>" class="btn btn-sm" title="Descarga para Excel las intervenciones que cumplen estos filtros"><?= icon('download') ?> Descargar tabla</a>
      <a href="fichaje_form.php" class="btn btn-sm btn-primary"><?= icon('plus') ?> Añadir a mano</a>
    </div>
  </div>

  <?php if (!$filas): ?>
    <div class="empty-state">
      <?= icon('clock') ?>
      <p>No hay fichajes con estos filtros.</p>
      <a href="temporizador.php" class="btn btn-primary btn-sm">Ir al temporizador</a>
    </div>
  <?php else: ?>
  <form method="post" action="fichaje_accion.php" id="lote">
    <?= csrfField() ?>
    <input type="hidden" name="accion" value="facturar_lote">
    <input type="hidden" name="volver" value="<?= e($volver) ?>">
    <div class="bulk-bar" data-bulk-bar hidden>
      <span data-bulk-count>0 seleccionados</span>
      <button class="btn btn-sm" name="valor" value="1"><?= icon('check') ?> Marcar facturados</button>
      <button class="btn btn-sm btn-ghost" name="valor" value="0">Marcar pendientes</button>
    </div>
  </form>
  <div class="table-wrap">
    <table class="table table-densa">
      <thead>
        <tr>
          <th class="check-col"><input type="checkbox" data-check-all aria-label="Seleccionar todos"></th>
          <th>Fecha</th>
          <th>Cliente / proyecto</th>
          <?php if ($verPropietario): ?><th>Usuario</th><?php endif; ?>
          <th class="right">Duración</th>
          <th class="right" title="Mínimo <?= TARIFA_MINIMO_MIN ?> min, bloques de <?= TARIFA_BLOQUE_MIN ?> min y <?= TARIFA_CORTESIA_MIN ?> min de cortesía">Contabiliza</th>
          <th class="right">Importe</th>
          <th>Cobro</th>
          <th class="right">Acciones</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($filas as $r): $activo = $r['fin'] === null; ?>
        <tr class="<?= $activo ? 'row-live' : '' ?>">
          <td class="check-col"><input type="checkbox" name="ids[]" value="<?= (int) $r['id'] ?>" form="lote" data-check aria-label="Seleccionar"></td>
          <td class="nowrap">
            <strong><?= fecha($r['inicio'], 'd/m/Y') ?></strong>
            <div class="muted small"><?= fecha($r['inicio'], 'H:i') ?>–<?= $activo ? '<span class="badge badge-live">en marcha</span>' : fecha($r['fin'], 'H:i') ?></div>
          </td>
          <td>
            <strong><?= e($r['cliente']) ?></strong><?php if ($r['proyecto']): ?> <span class="muted">· <?= e($r['proyecto']) ?></span><?php endif; ?>
            <?php if ($texto = $r['descripcion'] ?: $r['motivo']): ?><div class="muted clamp"><?= e(mb_strimwidth($texto, 0, 110, '…')) ?></div><?php endif; ?>
          </td>
          <?php if ($verPropietario): ?>
            <td><span class="cell-user"><span class="avatar sm"><?= e(iniciales($r['propietario'])) ?></span><?= e($r['propietario']) ?></span></td>
          <?php endif; ?>
          <td class="right nowrap"><?= e(duracion($r['segundos'])) ?></td>
          <td class="right nowrap"><strong><?= e(horasDecimal(segundosFacturables($r['segundos']))) ?> h</strong></td>
          <td class="right nowrap"><?= ($imp = importeAFacturar($r)) !== null ? e(dinero($imp)) : '<span class="muted">—</span>' ?></td>
          <td><div class="cobro">
            <?php if ($r['personal']): ?><span class="badge">Personal</span><?php endif; ?>
            <?php if ($r['tipo'] !== 'facturable'): ?><?= badgeTipo($r['tipo']) ?><?php endif; ?>
            <?php if ($r['num_fm'] && in_array($r['tipo'], ['facturable', 'garantia'], true)): ?><small class="muted nowrap">Parte <?= e($r['num_fm']) ?></small>
            <?php elseif ($r['tipo'] === 'garantia' && $r['con_parte'] !== null): ?><small class="muted"><?= $r['con_parte'] ? 'Con parte' : 'Sin parte' ?></small><?php endif; ?>
            <?php $extra = segundosAFacturar($r);
              $falta = fmActivo() && !$r['personal'] && !$r['facturado'] && $r['fm_id'] === null;
              if ($falta || ($r['por_cerrar'] && !$activo)): ?>
              <a class="link-aviso" href="<?= $activo ? 'temporizador.php' : 'fichaje_cierre.php' ?>?<?= e(http_build_query(['id' => $r['id'], 'volver' => $volver])) ?>"><?= $falta ? 'Falta el cliente en FileMaker' : 'Lista para cerrar' ?></a>
            <?php elseif ($r['personal'] && $r['coste_hora'] === null): ?>
            <?php elseif ($r['tipo'] === 'bono' && $extra > 0 && !$r['exceso_aparte'] && !$r['facturado']): ?>
              <a class="link-aviso" href="fichaje_cierre.php?<?= e(http_build_query(['id' => $r['id'], 'volver' => $volver])) ?>">Faltan <?= e(horasMin($extra / 60)) ?> de bono</a>
            <?php elseif ($r['tipo'] === 'facturable' || $extra > 0): ?>
            <form method="post" action="fichaje_accion.php">
              <?= csrfField() ?>
              <input type="hidden" name="accion" value="facturado">
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <input type="hidden" name="valor" value="<?= $r['facturado'] ? '0' : '1' ?>">
              <input type="hidden" name="volver" value="<?= e($volver) ?>">
              <button class="badge-btn <?= $r['facturado'] ? 'badge-success' : 'badge-warning' ?>" title="Cambiar">
                <?= $r['facturado'] ? icon('check') . 'Facturado' : 'Pendiente' ?><?= $r['tipo'] === 'bono' ? ' ' . e(horasMin($extra / 60)) : '' ?>
              </button>
            </form>
            <?php endif; ?>
            <?php if ($r['por_anotar']): ?><a class="link-aviso" href="fichaje_cierre.php?<?= e(http_build_query(['id' => $r['id'], 'volver' => $volver])) ?>">Por anotar en FileMaker</a><?php endif; ?></div>
          </td>
          <td class="right actions">
            <?php if ($activo): ?>
              <form method="post" action="fichaje_accion.php">
                <?= csrfField() ?>
                <input type="hidden" name="accion" value="detener">
                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                <input type="hidden" name="volver" value="<?= e($volver) ?>">
                <button class="icon-btn danger" title="Detener"><?= icon('stop') ?></button>
              </form>
            <?php endif; ?>
            <a href="fichaje_form.php?id=<?= (int) $r['id'] ?>" class="icon-btn" title="Editar"><?= icon('edit') ?></a>
            <form method="post" action="fichaje_borrar.php" data-confirm="¿Eliminar este fichaje de <?= e($r['cliente']) ?>?">
              <?= csrfField() ?>
              <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <input type="hidden" name="volver" value="<?= e($volver) ?>">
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

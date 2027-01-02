<?php
/**
 * Tarifas planas por mes: horas dedicadas a cada cliente y, al entrar en uno, sus partes.
 *   tarifas_planas.php?mes=2026-12            resumen de todos
 *   tarifas_planas.php?mes=2026-12&cliente=5  partes del cliente (imprimible)
 * Las horas respetan la propiedad: el usuario ve las suyas; el admin, todas o "Ver datos de".
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

$mes = $_GET['mes'] ?? '';
$d = is_string($mes) ? DateTime::createFromFormat('!Y-m', $mes) : false;
if (!$d || $d->format('Y-m') !== $mes) {
    $d = new DateTime('first day of this month 00:00');
    $mes = $d->format('Y-m');
}
$rango = [':d1' => $d->format('Y-m-d'), ':d2' => (clone $d)->modify('+1 month')->format('Y-m-d')];
$cli = ($cid = intParam($_GET, 'cliente')) ? (cliente($cid) ?? abort(404, 'El cliente no existe.')) : null;
$meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$nombreMes = $meses[(int) $d->format('n') - 1] . ' de ' . $d->format('Y');

[$own, $params] = ownerScope('f');
$seg = sqlSegundos('f');
$fac = sqlFacturable($seg);
$filtro = "$own AND f.tipo = 'tarifa_plana' AND f.fin IS NOT NULL AND f.inicio >= :d1 AND f.inicio < :d2";

if ($cli) {
    $partes = query(
        "SELECT f.id, f.inicio, f.fin, f.descripcion, p.nombre AS proyecto, u.nombre AS tecnico, $seg AS segundos
         " . SQL_FICHAJES_FROM . " WHERE $filtro AND f.cliente_id = :c ORDER BY f.inicio",
        $params + $rango + [':c' => $cli['id']]
    )->fetchAll();
    $real = array_sum(array_column($partes, 'segundos'));
    $contab = array_sum(array_map(fn ($p) => segundosFacturables($p['segundos']), $partes));
} else {
    // Los clientes con tarifa plana salen aunque ese mes no hayan tenido trabajo
    $filas = query(
        "SELECT c.id, c.nombre, c.cuota_mensual, COALESCE(h.partes, 0) AS partes, COALESCE(h.real_seg, 0) AS real_seg, COALESCE(h.fac_seg, 0) AS fac_seg
           FROM clientes c
      LEFT JOIN (SELECT f.cliente_id, COUNT(*) AS partes, SUM($seg) AS real_seg, SUM($fac) AS fac_seg
                   FROM fichajes f WHERE $filtro GROUP BY f.cliente_id) h ON h.cliente_id = c.id
          WHERE h.partes > 0 OR ((c.tipo_habitual = 'tarifa_plana'" . (fmActivo() ? ' OR c.fm_tarifa = 1' : '') . ") AND c.activo = 1)
          ORDER BY fac_seg DESC, c.nombre",
        $params + $rango
    )->fetchAll();
}

$pageTitle = $cli ? 'Partes de tarifa plana' : 'Tarifas planas';
require __DIR__ . '/../templates/header.php';
?>
<form method="get" class="btn-row no-print" style="margin-bottom: 16px">
  <?php if ($cli): ?><input type="hidden" name="cliente" value="<?= (int) $cli['id'] ?>"><?php endif; ?>
  <a class="btn btn-sm" href="<?= e(urlWith(['mes' => (clone $d)->modify('-1 month')->format('Y-m')])) ?>">Mes anterior</a>
  <input type="month" name="mes" value="<?= e($mes) ?>" data-autosubmit aria-label="Mes" style="width: auto">
  <a class="btn btn-sm" href="<?= e(urlWith(['mes' => (clone $d)->modify('+1 month')->format('Y-m')])) ?>">Mes siguiente</a>
  <?php if ($cli): ?>
    <a class="btn btn-sm btn-ghost" href="<?= e(urlWith(['cliente' => null])) ?>">Todos los clientes</a>
    <button type="button" class="btn btn-sm btn-primary" data-print><?= icon('print') ?> Imprimir</button>
  <?php endif; ?>
</form>

<?php if ($cli): ?>
<article class="card documento">
  <header class="doc-cab">
    <div><h2><?= e($cli['nombre']) ?></h2><span class="muted">Tarifa plana · partes de <?= e($nombreMes) ?></span></div>
    <div class="right"><span class="muted">Horas</span><strong><?= e(horasMin($contab / 60)) ?></strong><span class="muted small"><?= e(duracion($real)) ?> reales</span></div>
  </header>
  <?php if (!$partes): ?>
    <p class="muted">No hay partes este mes.</p>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Fecha</th><th>Técnico</th><th>Trabajo realizado</th><th class="right">Horas</th></tr></thead>
      <tbody>
      <?php foreach ($partes as $p): ?>
        <tr>
          <td class="nowrap"><strong><?= fecha($p['inicio'], 'd/m/Y') ?></strong><div class="muted small"><?= fecha($p['inicio'], 'H:i') ?>–<?= fecha($p['fin'], 'H:i') ?></div></td>
          <td><?= e($p['tecnico']) ?></td>
          <td><?php if ($p['proyecto']): ?><strong><?= e($p['proyecto']) ?></strong><?php endif; ?>
            <div class="parte-desc"><?= $p['descripcion'] ? e($p['descripcion']) : '<span class="muted">Sin descripción</span>' ?></div>
            <a href="fichaje_form.php?id=<?= (int) $p['id'] ?>" class="small no-print">Editar parte</a></td>
          <td class="right nowrap"><strong><?= e(horasMin(segundosFacturables($p['segundos']) / 60)) ?></strong></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</article>
<?php else: ?>
<section class="card">
  <div class="card-head"><h3><?= e(mb_strtoupper(mb_substr($nombreMes, 0, 1)) . mb_substr($nombreMes, 1)) ?></h3></div>
  <?php if (!$filas): ?>
    <div class="empty-state"><?= icon('repeat') ?><p>No hay clientes con tarifa plana. Se indica en la ficha del cliente, en «Tipo habitual al fichar».</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Cliente</th><th class="right">Partes</th><th class="right">Tiempo real</th><th class="right">Horas</th><th class="right">Cuota</th><th class="right" title="Cuota dividida entre las horas del mes">€/h resultante</th></tr></thead>
      <tbody>
      <?php foreach ($filas as $r): ?>
        <tr>
          <td><a href="<?= e(urlWith(['mes' => $mes, 'cliente' => $r['id']])) ?>"><strong><?= e($r['nombre']) ?></strong></a></td>
          <td class="right"><?= (int) $r['partes'] ?></td>
          <td class="right nowrap"><?= e(duracion($r['real_seg'])) ?></td>
          <td class="right nowrap"><strong><?= e(horasMin($r['fac_seg'] / 60)) ?></strong></td>
          <td class="right nowrap"><?= $r['cuota_mensual'] !== null ? e(dinero($r['cuota_mensual'])) : '<span class="muted">—</span>' ?></td>
          <td class="right nowrap"><?= $r['cuota_mensual'] !== null && $r['fac_seg'] > 0 && (isAdmin() && viewingUserId() === null) ? e(dinero($r['cuota_mensual'] / ($r['fac_seg'] / 3600))) : '<span class="muted">—</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../templates/footer.php';

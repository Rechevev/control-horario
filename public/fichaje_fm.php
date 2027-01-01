<?php
/**
 * Lo que una intervención tiene anotado en FileMaker y lo que falta.
 *   reintentar: anota lo que falte (antes mira si un intento cortado llegó a guardarse).
 *   liberar:    la línea de tarifa plana o el parte se ha borrado a mano en FileMaker.
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

$f = requireOwned('fichajes', $_GET['id'] ?? null);
$id = (int) $f['id'];
$volver = destinoVolver($_GET['volver'] ?? '', 'fichajes.php');
if (!fmEscribe() || !fichajeAnotado($id)) {
    redirect($volver);
}
$esParte = !in_array($f['tipo'], ['bono', 'tarifa_plana'], true);

if (isPost()) {
    if (input('accion') === 'liberar') {
        // Un parte solo se vuelve a crear si el anterior ya no está
        try {
            $sigue = $esParte && fmParteExiste($id) ? 'El parte sigue en FileMaker. Bórralo allí antes, para que no quede repetido.' : null;
        } catch (FileMakerError) {
            $sigue = 'No se ha podido comprobar en FileMaker si el parte está borrado. Vuelve a intentarlo.';
        }
        if ($sigue) {
            flash('warning', $sigue);
            redirect('fichaje_fm.php?' . http_build_query(['id' => $id, 'volver' => $volver]));
        }
        query("UPDATE fm_lineas SET estado = 'pendiente', fm_registro = NULL, numero = NULL WHERE fichaje_id = :f AND bono_id = 0", [':f' => $id]);
        flash('success', 'La intervención vuelve a estar por anotar.');
        redirect('fichaje_cierre.php?' . http_build_query(['id' => $id, 'volver' => $volver]));
    }
    $aviso = anotarEnFm($id);
    if ($aviso) {
        flash('warning', $aviso);
    } elseif (!$esParte) {
        flash('success', 'Horas anotadas en FileMaker.');
    }
    redirect($aviso ? 'fichaje_fm.php?' . http_build_query(['id' => $id, 'volver' => $volver]) : $volver);
}

$lineas = lineasFm($id);
$faltan = array_filter($lineas, fn ($l) => $l['estado'] !== 'hecha');
$textos = [
    'hecha'     => ['badge-success', 'Anotado'],
    'enviando'  => ['badge-warning', 'Sin confirmar'],
    'pendiente' => ['badge-warning', 'Por anotar'],
];

$sinSelector = true;
$pageTitle = 'Intervención en FileMaker';
require __DIR__ . '/../templates/header.php';
?>
<section class="card narrow">
  <div class="cierre-resumen">
    <div>
      <h2><?= e(cliente((int) $f['cliente_id'])['nombre']) ?></h2>
      <span class="muted"><?= fecha($f['inicio'], 'd/m/Y H:i') ?>–<?= fecha($f['fin'], 'H:i') ?></span>
    </div>
  </div>
  <ul class="reparto">
    <?php foreach ($lineas as $l): ?>
      <li><span><?php if ($l['bono_id']): ?><a href="bono.php?id=<?= (int) $l['bono_id'] ?>">Bono <?= e($l['numero']) ?></a><?php else: ?><?= $esParte ? 'Parte' : 'Tarifa plana' ?> <?= e($l['numero']) ?><?php endif; ?>
          <span class="muted">· <?= e(horasMin($esParte ? segundosFacturables(strtotime($f['fin']) - strtotime($f['inicio'])) / 60 : $l['minutos'])) ?></span></span>
        <span class="badge <?= $textos[$l['estado']][0] ?>"><?= $textos[$l['estado']][1] ?></span></li>
    <?php endforeach; ?>
  </ul>
  <?php if ($faltan): ?>
    <p class="hint">Si se cortó la conexión, antes de anotar se comprueba en FileMaker si <?= $esParte ? 'el parte ya está, para no repetirlo' : 'las horas ya están, para no repetirlas' ?>.</p>
  <?php else: ?>
    <p class="hint">Para cambiar sus horas, su cliente o su tipo, borra antes <?= $esParte ? 'el parte' : 'la línea' ?> en FileMaker<?= $f['tipo'] === 'bono' ? ' y márcala como «Por anotar» en la ficha del bono' : '' ?>.</p>
  <?php endif; ?>
  <div class="form-actions">
    <?php if ($f['tipo'] !== 'bono' && !$faltan): ?>
      <form method="post" data-confirm="<?= $esParte ? '¿Has borrado ya el parte en FileMaker? Si no, quedaría repetido.' : '¿Has borrado ya la línea en FileMaker? Si no, sus horas contarían dos veces.' ?>">
        <?= csrfField() ?><input type="hidden" name="accion" value="liberar"><button class="btn btn-ghost">He borrado <?= $esParte ? 'el parte' : 'la línea' ?> en FileMaker</button>
      </form>
    <?php endif; ?>
    <?php if ($faltan): ?>
      <form method="post"><?= csrfField() ?><input type="hidden" name="accion" value="reintentar"><button class="btn btn-primary"><?= icon('check') ?> <?= $esParte ? 'Volver a intentarlo' : 'Anotar lo que falta' ?></button></form>
    <?php else: ?><a class="btn btn-primary" href="<?= e($volver) ?>">Volver</a><?php endif; ?>
  </div>
</section>
<?php require __DIR__ . '/../templates/footer.php';

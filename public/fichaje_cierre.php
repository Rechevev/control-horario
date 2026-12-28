<?php
/**
 * Cierre de una intervención ya terminada: confirma de qué tipo es y, si se cobra
 * con bono y no quedan horas suficientes, pregunta si se crea un bono nuevo (con su
 * albarán) o si la diferencia se factura aparte.
 *   fichaje_cierre.php?id=5&volver=fichajes.php
 * El tiempo ya está guardado: salir sin confirmar no pierde nada.
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

$f = requireOwned('fichajes', $_GET['id'] ?? null);
$id = (int) $f['id'];
$cid = (int) $f['cliente_id'];
$volver = destinoVolver($_GET['volver'] ?? '', 'temporizador.php');
if ($f['fin'] === null) {
    redirect("temporizador.php?id=$id");
}
if (fichajeAnotado($id)) {
    flash('warning', AVISO_ANOTADO);
    redirect($volver);
}
// Con FileMaker activo se mira allí cómo están el bono y la tarifa plana en este momento
$fm = fmActivo();
$avisoFm = $fm ? sincronizarBonos($cid) : null;
$errores = [];
$tipo = $f['tipo'];
$decision = $f['exceso_aparte'] ? 'aparte' : '';
$importeTxt = decimalInput(importeUltimoBono($cid));
$costeTxt = decimalInput($f['coste_hora']);

if (isPost()) {
    $tipo = input('tipo');
    $decision = in_array(input('decision'), ['nuevo', 'aparte'], true) ? input('decision') : '';
    $importeTxt = input('importe_bono', $importeTxt);
    $costeTxt = input('coste_hora', $costeTxt);
    $importe = parseDecimal($importeTxt);
    $coste = parseDecimal($costeTxt);
    if (!isset(TIPOS_FICHAJE[$tipo])) {
        $errores['tipo'] = 'Elige el tipo de intervención.';
        $tipo = $f['tipo'];
    }
    if ($importe === false) {
        $errores['importe'] = 'Escribe un importe válido, por ejemplo 350,00.';
    }
    if ($coste === false) {
        $errores['coste'] = 'Escribe un importe válido, por ejemplo 45,00.';
    }
    if ($fm && $tipo === 'bono' && $avisoFm !== null && $decision !== 'aparte') {
        $errores['tipo'] = 'No se puede descontar del bono sin leerlo antes. El tiempo ya está guardado: puedes cerrarla más tarde.';
    }
    if ($fm && $decision === 'nuevo') {
        $decision = '';
    }
    if (!$errores) {
        [$guard, $gp] = writeGuard();
        query(
            "UPDATE fichajes
                SET exceso_aparte = IF(tipo = :t0, exceso_aparte, 0), facturado = :fa,
                    facturado_en = IF(:fa2 = 1, facturado_en, NULL), tipo = :t, coste_hora = :ch
              WHERE id = :id $guard",
            [':t0' => $tipo, ':t' => $tipo, ':ch' => $coste, ':id' => $id,
             ':fa' => $fa = facturadoSegunTipo($tipo, (bool) $f['facturado'], $f), ':fa2' => $fa] + $gp
        );
        $ultimo = (int) query('SELECT COALESCE(MAX(id), 0) FROM bonos')->fetchColumn();
        $falta = repartirEnBonos($id, $decision, $importe);
        if ($falta > 0 && $decision === '' && !$f['facturado']) {
            flash('warning', 'No quedan horas suficientes en el bono. Elige qué hacer con lo que falta (' . horasMin($falta) . ').');
            redirect('fichaje_cierre.php?' . http_build_query(['id' => $id, 'volver' => $volver]));
        }

        $partes = array_map(fn ($c) => horasMin($c['minutos']) . ' de ' . $c['codigo'], consumosDeFichaje($id));
        flash('success', 'Intervención cerrada como ' . mb_strtolower(TIPOS_FICHAJE[$tipo])
            . ($partes ? ': ' . implode(' y ', $partes) : '') . '.'
            . ($falta > 0 ? ' Se facturan aparte ' . horasMin($falta) . '.' : ''));
        // Si se ha creado un bono, se enseña su albarán
        $nuevos = query(
            'SELECT a.id, a.numero, b.codigo FROM bono_consumos bc
               JOIN bonos b ON b.id = bc.bono_id JOIN albaranes a ON a.bono_id = b.id
              WHERE bc.fichaje_id = :f AND b.id > :u ORDER BY b.id',
            [':f' => $id, ':u' => $ultimo]
        )->fetchAll();
        if ($decision === 'nuevo' && $nuevos) {
            foreach ($nuevos as $n) {
                flash('success', "Creado el bono {$n['codigo']} con el albarán {$n['numero']}.");
            }
            redirect('albaran.php?id=' . (int) $nuevos[0]['id']);
        }
        redirect($volver);
    }
}

$cli = cliente($cid);
$pro = $f['proyecto_id'] ? proyecto((int) $f['proyecto_id']) : null;
$prev = previsionBono($f);
$cobro = cobroCliente($cid);
$habia = $cobro['saldo'] + array_sum(array_column(consumosDeFichaje($id), 'minutos'));   // antes de esta intervención
$seg = strtotime($f['fin']) - strtotime($f['inicio']);
$tarifa = 'Incluida en su cuota. Se añade a sus partes del mes.';
if ($fm && $avisoFm === null) {
    try {
        $tarifa = textoTarifas(tarifasAbiertas($cid));
    } catch (FileMakerError) {
        $tarifa = 'Incluida en su cuota. No se ha podido leer su tarifa de FileMaker.';
    }
}
$explica = [
    'facturable'   => 'Queda pendiente de facturar.',
    'garantia'     => 'Cuenta como tiempo trabajado, sin coste para el cliente.',
    'tarifa_plana' => $tarifa,
    'bono'         => $habia > 0 ? 'Tenía ' . horasMin($habia) . ' antes de esta intervención.'
                      : ($cobro['bonos'] ? 'Su bono está agotado.' : ($fm ? 'No tiene ningún bono abierto en FileMaker.' : 'Este cliente todavía no tiene ningún bono.')),
];
// Si el exceso ya se facturó, no hay nada que decidir
$preguntar = $prev['falta'] > 0 && !($f['tipo'] === 'bono' && $f['facturado']);

$sinSelector = true;
$pageTitle = 'Cerrar intervención';
require __DIR__ . '/../templates/header.php';
?>
<section class="card narrow">
  <div class="cierre-resumen">
    <div>
      <h2><?= e($cli['nombre']) ?></h2>
      <span class="muted"><?= e($pro['nombre'] ?? 'Sin proyecto') ?> · <?= fecha($f['inicio'], 'd/m/Y H:i') ?>–<?= fecha($f['fin'], 'H:i') ?></span>
    </div>
    <div class="cierre-horas">
      <div><small class="muted">Tiempo real</small><strong><?= e(duracion($seg)) ?></strong></div>
      <div><small class="muted">Se contabilizan</small><strong><?= e(horasMin($prev['necesita'])) ?></strong></div>
    </div>
  </div>

  <?php if ($avisoFm !== null): ?>
    <div class="alert alert-warning"><?= e($avisoFm) ?>
      <?php if (isAdmin()): ?><a href="cliente_form.php?id=<?= $cid ?>">Ficha del cliente</a><?php endif; ?></div>
  <?php endif; ?>
  <form method="post" class="form cierre-form" id="cierre-form">
    <?= csrfField() ?>
    <fieldset>
      <legend>¿Cómo se cobra esta intervención?</legend>
      <div class="opciones">
        <?php foreach (TIPOS_FICHAJE as $k => $nombre): ?>
          <label class="opcion">
            <input type="radio" name="tipo" value="<?= e($k) ?>" required <?= $tipo === $k ? 'checked' : '' ?>>
            <span><strong><?= e($nombre) ?></strong><small><?= e($explica[$k]) ?></small></span>
          </label>
        <?php endforeach; ?>
      </div>
      <?php if (isset($errores['tipo'])): ?><small class="error"><?= e($errores['tipo']) ?></small><?php endif; ?>
    </fieldset>

    <fieldset class="panel-bono" data-panel="bono">
      <ul class="reparto">
        <?php foreach ($prev['reparto'] as $r): ?>
          <li><span><?= $fm ? 'Bono ' : '' ?><?= e($r['codigo']) ?> <span class="muted">· tenía <?= e(horasMin($r['saldo'])) ?></span></span>
            <strong><?= $r['minutos'] === $r['saldo'] ? 'se completa con ' : 'se descuentan ' ?><?= e(horasMin($r['minutos'])) ?></strong></li>
        <?php endforeach; ?>
        <?php if ($prev['falta'] > 0): ?>
          <li class="falta"><span>Sin horas de bono</span><strong><?= e(horasMin($prev['falta'])) ?></strong></li>
        <?php endif; ?>
      </ul>
      <?php if ($preguntar): $n = $prev['nuevos']; ?>
        <?php if ($fm): ?>
          <p class="pregunta">Faltan <?= e(horasMin($prev['falta'])) ?> de bono</p>
          <p class="hint">Si el cliente quiere otro, créalo en FileMaker con su albarán y <a href="<?= e(urlWith([])) ?>">vuelve a comprobarlo</a>. El tiempo ya está guardado.</p>
        <?php else: ?><p class="pregunta">¿Crear <?= $n === 1 ? 'un bono nuevo' : "$n bonos nuevos" ?> de <?= e(horasMin(BONO_HORAS * 60)) ?>?</p><?php endif; ?>
        <div class="opciones">
          <?php if (!$fm): ?><label class="opcion">
            <input type="radio" name="decision" value="nuevo" required <?= $decision === 'nuevo' ? 'checked' : '' ?>>
            <span><strong>Sí, crear <?= $n === 1 ? 'bono y albarán' : 'bonos y albaranes' ?></strong>
              <small>Tras descontar <?= e(horasMin($prev['falta'])) ?>, quedan <?= e(horasMin($n * BONO_HORAS * 60 - $prev['falta'])) ?>.</small></span>
          </label><?php endif; ?>
          <label class="opcion">
            <input type="radio" name="decision" value="aparte" required <?= $decision === 'aparte' ? 'checked' : '' ?>>
            <span><strong><?= $fm ? 'Facturar aparte' : 'No, facturar aparte' ?></strong><small>Pendiente de facturar: <?= e(horasMin($prev['falta'])) ?>.</small></span>
          </label>
        </div>
        <?php if (!$fm): ?><fieldset class="panel-campo" data-panel="bono" data-decision="nuevo">
          <div class="field">
            <label for="importe_bono">Importe <?= $n === 1 ? 'del bono' : 'de cada bono' ?> <span class="muted">(opcional)</span></label>
            <div class="input-suffix"><input id="importe_bono" name="importe_bono" value="<?= e($importeTxt) ?>" inputmode="decimal" placeholder="0,00"><span>€</span></div>
            <?php if (isset($errores['importe'])): ?><small class="error"><?= e($errores['importe']) ?></small><?php endif; ?>
          </div>
        </fieldset><?php endif; ?>
      <?php endif; ?>
    </fieldset>

    <fieldset class="panel-campo" data-panel="facturable<?= $preguntar ? ' bono' : '' ?>" data-decision="aparte">
      <div class="field">
        <label for="coste_hora">Coste por hora <span class="muted">(opcional)</span></label>
        <div class="input-suffix"><input id="coste_hora" name="coste_hora" value="<?= e($costeTxt) ?>" inputmode="decimal" placeholder="0,00"><span>€/h</span></div>
        <?php if (isset($errores['coste'])): ?><small class="error"><?= e($errores['coste']) ?></small><?php endif; ?>
      </div>
    </fieldset>

    <div class="form-actions">
      <a href="fichaje_form.php?id=<?= $id ?>" class="btn btn-ghost"><?= icon('edit') ?> Corregir horas</a>
      <button class="btn btn-primary" <?= $preguntar && $tipo === 'bono' ? '' : 'autofocus' ?>><?= icon('check') ?> Confirmar</button>
    </div>
  </form>
</section>
<?php require __DIR__ . '/../templates/footer.php';

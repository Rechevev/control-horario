<?php
/**
 * Cierre de una intervención ya terminada: confirma de qué tipo es y, si se cobra
 * con bono y no quedan horas suficientes, pregunta si se crea un bono nuevo (con su
 * albarán) o si la diferencia se factura aparte.
 *   fichaje_cierre.php?id=5&volver=fichajes.php
 * Si la app escribe en FileMaker, al confirmar anota allí las horas y crea los bonos.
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
    if (fmEscribe()) {
        redirect('fichaje_fm.php?' . http_build_query(['id' => $id, 'volver' => $volver]));
    }
    flash('warning', AVISO_ANOTADO);
    redirect($volver);
}
// Con FileMaker activo se mira allí cómo están el bono y la tarifa plana en este momento
$fm = fmActivo();
$escribe = fmEscribe();
$avisoFm = $fm ? sincronizarBonos($cid) : null;
$tarifas = [];
$tarifa = 'Incluida en su cuota. Se añade a sus partes del mes.';
if ($fm && $avisoFm === null) {
    try {
        $tarifa = textoTarifas($tarifas = tarifasAbiertas($cid));
    } catch (FileMakerError) {
        $tarifa = 'Incluida en su cuota. No se ha podido leer su tarifa de FileMaker.';
    }
}
$bonosLibres = $escribe ? bonosConSaldo($cid) : [];
$tarifaId = $tarifas[0]['registro'] ?? 0;
$actuacion = FM_ACTUACIONES[0];
$bonoId = 0;
// La intervención es de quien la fichó; su id de FileMaker solo se pregunta la primera vez
$dueno = (int) $f['usuario_id'];
$tecnico = $escribe ? fmTecnico($dueno) : null;
$pedirTecnico = $escribe && $tecnico === null;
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
    if ($fm && !$escribe && $decision === 'nuevo') {
        $decision = '';
    }
    $tarifaId = intParam($_POST, 'tarifa') ?? $tarifaId;
    $actuacion = in_array(input('actuacion'), FM_ACTUACIONES, true) ? input('actuacion') : $actuacion;
    $bonoId = in_array(intParam($_POST, 'bono'), array_map(fn ($b) => (int) $b['id'], $bonosLibres), true) ? intParam($_POST, 'bono') : 0;
    $elegida = array_values(array_filter($tarifas, fn ($t) => $t['registro'] === $tarifaId))[0] ?? null;
    if ($escribe && in_array($tipo, ['bono', 'tarifa_plana'], true) && !$errores) {
        if ($pedirTecnico) {
            $tecnico = mb_strtoupper(input('fm_tecnico'));
            if ($err = $tecnico === '' ? 'Indica el id de técnico, por ejemplo E4.' : validarTecnico($tecnico, $dueno)) {
                $errores['tecnico'] = $err;
            } else {
                query('UPDATE usuarios SET fm_tecnico = :t WHERE id = :u', [':t' => $tecnico, ':u' => $dueno]);
                $pedirTecnico = false;
            }
        }
        if ($tipo === 'tarifa_plana' && !$elegida) {
            $errores['tipo'] = $avisoFm !== null || str_contains($tarifa, 'No se ha podido')
                ? 'No se puede anotar en la tarifa plana sin leerla antes. El tiempo ya está guardado: puedes cerrarla más tarde.'
                : 'No tiene ninguna tarifa plana abierta en FileMaker. Elige otro tipo o ábrela allí.';
        }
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
        $falta = repartirEnBonos($id, $decision, $importe, $bonoId);
        // Bonos que faltan, en FileMaker: cada uno con las horas del que se acaba
        $horas = $escribe && $decision === 'nuevo' && $falta > 0 ? horasBonoNuevo($cid, $id) : 0;
        for ($i = 0; $horas && $falta > 0 && $i < 5; $i++) {
            $aviso = crearBonoFm($cid, $horas, $tecnico);
            $falta = repartirEnBonos($id, 'nuevo');
            if ($aviso !== null) {
                flash('warning', $aviso);
                break;
            }
        }
        // Albarán que quedó pendiente de un bono creado antes desde la app
        if ($escribe && $tipo === 'bono' && !$horas && ($aviso = completarBonosFm($cid, $tecnico))) {
            flash('warning', $aviso);
        }
        if ($horas && $falta > 0) {
            redirect('fichaje_cierre.php?' . http_build_query(['id' => $id, 'volver' => $volver]));
        }
        if ($falta > 0 && $decision === '' && !$f['facturado']) {
            flash('warning', 'No quedan horas suficientes en el bono. Elige qué hacer con lo que falta (' . horasMin($falta) . ').');
            redirect('fichaje_cierre.php?' . http_build_query(['id' => $id, 'volver' => $volver]));
        }

        $partes = array_map(fn ($c) => horasMin($c['minutos']) . ' de ' . $c['codigo'], consumosDeFichaje($id));
        flash('success', 'Intervención cerrada como ' . mb_strtolower(TIPOS_FICHAJE[$tipo])
            . ($partes ? ': ' . implode(' y ', $partes) : '') . '.'
            . ($falta > 0 ? ' Se facturan aparte ' . horasMin($falta) . '.' : ''));
        if ($escribe && in_array($tipo, ['bono', 'tarifa_plana'], true)) {
            if ($tipo === 'tarifa_plana') {
                query('UPDATE fm_lineas SET fm_registro = :r, numero = :n, tipo_actuacion = :a WHERE fichaje_id = :f AND bono_id = 0',
                    [':r' => $elegida['registro'], ':n' => $elegida['numero'], ':a' => $actuacion, ':f' => $id]);
            }
            if ($aviso = anotarEnFm($id)) {
                flash('warning', $aviso);
                redirect('fichaje_cierre.php?' . http_build_query(['id' => $id, 'volver' => $volver]));
            }
            flash('success', 'Horas anotadas en FileMaker.');
            redirect($volver);
        }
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

    <?php if ($pedirTecnico): ?>
    <fieldset class="panel-campo ancho" data-panel="tarifa_plana bono">
      <div class="field">
        <label for="fm_tecnico"><?= $dueno === currentUserId() ? 'Tu id de técnico' : 'Id de técnico de ' . e(userOptions(false)[$dueno] ?? '') ?> en FileMaker</label>
        <input id="fm_tecnico" name="fm_tecnico" value="<?= e((string) $tecnico) ?>" maxlength="5" placeholder="Sin indicar" required autocomplete="off">
        <small class="hint">Por ejemplo, E4. Solo se pregunta esta vez: queda guardado para las siguientes intervenciones.</small>
        <?php if (isset($errores['tecnico'])): ?><small class="error"><?= e($errores['tecnico']) ?></small><?php endif; ?>
      </div>
    </fieldset>
    <?php endif; ?>
    <?php if ($escribe): ?>
    <fieldset class="panel-campo ancho" data-panel="tarifa_plana">
      <?php if (count($tarifas) > 1): ?>
      <div class="field">
        <label for="tarifa">Tarifa plana</label>
        <select id="tarifa" name="tarifa">
          <?php foreach ($tarifas as $t): ?><option value="<?= $t['registro'] ?>" <?= $t['registro'] === $tarifaId ? 'selected' : '' ?>>N.º <?= e($t['numero']) ?><?= $t['inicio'] ? ' · desde el ' . fecha($t['inicio'], 'd/m/Y') : '' ?> · lleva <?= e(horasMin($t['minutos'])) ?></option><?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>
      <div class="field">
        <label for="actuacion">Tipo de actuación</label>
        <select id="actuacion" name="actuacion">
          <?php foreach (FM_ACTUACIONES as $a): ?><option <?= $a === $actuacion ? 'selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?>
        </select>
      </div>
    </fieldset>
    <?php if (count($bonosLibres) > 1): ?>
    <fieldset class="panel-campo ancho" data-panel="bono">
      <div class="field">
        <label for="bono">Gastar primero</label>
        <select id="bono" name="bono">
          <option value="">El reparto que se muestra abajo</option>
          <?php foreach ($bonosLibres as $b): ?><option value="<?= (int) $b['id'] ?>" <?= (int) $b['id'] === $bonoId ? 'selected' : '' ?>>Bono <?= e($b['codigo']) ?> · quedan <?= e(horasMin(saldoBono($b))) ?></option><?php endforeach; ?>
        </select>
      </div>
    </fieldset>
    <?php endif; ?>
    <?php endif; ?>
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
        <?php if ($fm && !$escribe): ?>
          <p class="pregunta">Faltan <?= e(horasMin($prev['falta'])) ?> de bono</p>
          <p class="hint">Si el cliente quiere otro, créalo en FileMaker con su albarán y <a href="<?= e(urlWith([])) ?>">vuelve a comprobarlo</a>. El tiempo ya está guardado.</p>
        <?php else: ?><p class="pregunta">¿Crear <?= $n === 1 ? 'un bono nuevo' : "$n bonos nuevos" ?> de <?= e(horasMin($prev['horas'] * 60)) ?>?</p>
          <?php if ($escribe && $prev['horas'] !== FM_HORAS_TARIFA): ?><p class="hint">Su precio se negocia: habrá que ajustarlo en FileMaker según el acuerdo con el cliente.</p><?php endif; ?><?php endif; ?>
        <div class="opciones">
          <?php if (!$fm || $escribe): ?><label class="opcion">
            <input type="radio" name="decision" value="nuevo" required <?= $decision === 'nuevo' ? 'checked' : '' ?>>
            <span><strong>Sí, crear <?= $n === 1 ? 'bono y albarán' : 'bonos y albaranes' ?></strong>
              <small>Tras descontar <?= e(horasMin($prev['falta'])) ?>, quedan <?= e(horasMin($n * $prev['horas'] * 60 - $prev['falta'])) ?>.</small></span>
          </label><?php endif; ?>
          <label class="opcion">
            <input type="radio" name="decision" value="aparte" required <?= $decision === 'aparte' ? 'checked' : '' ?>>
            <span><strong><?= $fm && !$escribe ? 'Facturar aparte' : 'No, facturar aparte' ?></strong><small>Pendiente de facturar: <?= e(horasMin($prev['falta'])) ?>.</small></span>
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

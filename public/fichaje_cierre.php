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
if ($f['personal']) {
    redirect("fichaje_form.php?id=$id");        // lo personal no se cobra ni va a FileMaker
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
$bloqueada = faltaEnFm($cid);          // cliente nuevo: se guarda lo hecho, pero no se factura hasta que esté en FileMaker
$dia = substr($f['inicio'], 0, 10);
$avisoTarifa = false;
$elegida = null;          // la última tarifa plana del cliente
$tarifa = 'Incluida en su cuota. Se añade a sus partes del mes.';
if ($fm && $avisoFm === null) {
    try {
        $tarifa = textoTarifa($elegida = ultimaTarifa(tarifasAbiertas($cid), $dia), $dia);
    } catch (FileMakerError) {
        $avisoTarifa = true;
        $tarifa = 'Incluida en su cuota. No se ha podido leer su tarifa de FileMaker.';
    }
}
$actuacion = FM_ACTUACIONES[0];
// La intervención es de quien la fichó; su id de FileMaker solo se pregunta la primera vez
$dueno = (int) $f['usuario_id'];
$tecnico = $escribe ? fmTecnico($dueno) : null;
$pedirTecnico = $escribe && $tecnico === null;
$errores = [];
// Si no es garantía, va al bono o a la tarifa plana que tenga el cliente ahora; si tiene ambos, hay que elegir
$cobro = cobroCliente($cid);
$dobles = tieneAmbos($cobro);
$tipo = $f['tipo'];
if ($fm && $tipo !== 'garantia' && !$f['facturado'] && ($_GET['tipo'] ?? '') !== $tipo) {
    $tipo = match (true) {
        $dobles => '',
        $tipo === 'bono' && consumosDeFichaje($id) !== [] => 'bono',        // ya tiene horas reservadas en uno
        default => $cobro['tipo'],
    };
}
$decision = $f['exceso_aparte'] ? 'aparte' : '';
$importeTxt = decimalInput(importeUltimoBono($cid));
$costeTxt = decimalInput($f['coste_hora']);
$motivo = (string) $f['motivo'];
$trabajo = (string) $f['descripcion'];
$conParte = $f['con_parte'] === null ? '' : (string) $f['con_parte'];      // solo garantía: '1', '0' o sin decidir
// Solo partes: dónde ha sido. Lo fichado desde una conexión de AnyDesk se propone como remoto
$lugar = $f['lugar'] ?? (query('SELECT 1 FROM conexiones_anydesk WHERE fichaje_id = :f LIMIT 1', [':f' => $id])->fetchColumn() ? 'remoto' : '');
$salidaTxt = decimalInput($f['tipo'] === 'facturable' && $f['salida'] !== null ? $f['salida'] : PRECIO_SALIDA);

if (isPost() && $bloqueada) {
    $motivo = input('motivo');
    $trabajo = input('descripcion');
    if (mb_strlen($motivo) > 500) {
        $errores['motivo'] = 'El motivo es demasiado largo (500 caracteres como mucho).';
    }
    if ($trabajo === '' || mb_strlen($trabajo) > 20000) {
        $errores['trabajo'] = $trabajo === '' ? 'Indica el trabajo efectuado.' : 'El texto es demasiado largo.';
    }
    if (!$errores) {
        [$guard, $gp] = writeGuard();
        query("UPDATE fichajes SET motivo = :mo, descripcion = :d WHERE id = :id $guard", [':mo' => $motivo ?: null, ':d' => $trabajo, ':id' => $id] + $gp);
        dejarPorCerrar($id);
        flash('success', 'Guardada. Queda por cerrar hasta que el cliente esté en FileMaker.');
        redirect($volver);
    }
}

if (isPost() && !$bloqueada) {
    $tipo = input('tipo');
    $decision = in_array(input('decision'), ['nuevo', 'aparte'], true) ? input('decision') : '';
    $importeTxt = input('importe_bono', $importeTxt);
    $costeTxt = input('coste_hora', $costeTxt);
    $motivo = input('motivo');
    $trabajo = input('descripcion');
    $conParte = in_array(input('con_parte'), ['0', '1'], true) ? input('con_parte') : '';
    if ($fm && $tipo === 'garantia' && $conParte === '') {
        $errores['parte'] = 'Elige si se crea un parte.';
    }
    $esParte = $fm && ($tipo === 'facturable' || ($tipo === 'garantia' && $conParte === '1'));
    $lugar = isset(LUGARES_PARTE[input('lugar')]) ? input('lugar') : '';
    $salidaTxt = input('salida', $salidaTxt);
    $salida = null;
    if ($esParte && $lugar === '') {
        $errores['lugar'] = 'Elige dónde ha sido.';
    } elseif ($esParte && $lugar === 'domicilio') {
        $salida = $tipo === 'garantia' ? 0.0 : parseDecimal($salidaTxt);      // en garantía el total es 0
        if ($salida === false || $salida === null) {
            $errores['salida'] = 'Escribe un importe válido, por ejemplo 30,00. Si no se cobra, pon 0.';
        }
    }
    if (mb_strlen($motivo) > 500) {
        $errores['motivo'] = 'El motivo es demasiado largo (500 caracteres como mucho).';
    }
    if ($trabajo === '' || mb_strlen($trabajo) > 20000) {
        $errores['trabajo'] = $trabajo === '' ? 'Indica el trabajo efectuado.' : 'El texto es demasiado largo.';
    }
    $importe = parseDecimal($importeTxt);
    $coste = parseDecimal($costeTxt);
    if (!isset(TIPOS_FICHAJE[$tipo])) {
        $errores['tipo'] = 'Elige el tipo de intervención.';
        $tipo = '';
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
    $actuacion = in_array(input('actuacion'), FM_ACTUACIONES, true) ? input('actuacion') : $actuacion;
    // Se crea su parte en FileMaker, salvo que ya conste como facturado
    $vaParte = $escribe && $esParte && !($tipo === 'facturable' && $f['facturado']);
    if ($vaParte && $avisoFm !== null) {
        $errores['tipo'] = 'No se puede crear el parte sin leer antes el cliente en FileMaker. El tiempo ya está guardado: puedes cerrarla más tarde.';
    }
    if ($escribe && ($vaParte || in_array($tipo, ['bono', 'tarifa_plana'], true)) && !$errores) {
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
                SET por_cerrar = 0, exceso_aparte = IF(tipo = :t0, exceso_aparte, 0), facturado = :fa,
                    facturado_en = IF(:fa2 = 1, facturado_en, NULL), tipo = :t, coste_hora = :ch, con_parte = :cp, lugar = :lu, salida = :sa, motivo = :mo, descripcion = :d
              WHERE id = :id $guard",
            [':t0' => $tipo, ':t' => $tipo, ':ch' => $coste, ':cp' => $fm && $tipo === 'garantia' ? (int) $conParte : null, ':lu' => $esParte ? $lugar : null, ':sa' => $salida, ':mo' => $motivo ?: null, ':d' => $trabajo, ':id' => $id,
             ':fa' => $fa = facturadoSegunTipo($tipo, (bool) $f['facturado'], $f), ':fa2' => $fa] + $gp
        );
        $ultimo = (int) query('SELECT COALESCE(MAX(id), 0) FROM bonos')->fetchColumn();
        $falta = repartirEnBonos($id, $decision, $importe);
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
            redirect('fichaje_cierre.php?' . http_build_query(['id' => $id, 'volver' => $volver, 'tipo' => $tipo]));
        }
        if ($falta > 0 && $decision === '' && !$f['facturado']) {
            flash('warning', 'No quedan horas suficientes en el bono. Elige qué hacer con lo que falta (' . horasMin($falta) . ').');
            redirect('fichaje_cierre.php?' . http_build_query(['id' => $id, 'volver' => $volver, 'tipo' => $tipo]));
        }

        $partes = array_map(fn ($c) => horasMin($c['minutos']) . ' de ' . $c['codigo'], consumosDeFichaje($id));
        flash('success', 'Intervención cerrada como ' . mb_strtolower(TIPOS_FICHAJE[$tipo])
            . ($partes ? ': ' . implode(' y ', $partes) : '') . '.'
            . ($falta > 0 ? ' Se facturan aparte ' . horasMin($falta) . '.' : ''));
        if ($vaParte || ($escribe && in_array($tipo, ['bono', 'tarifa_plana'], true))) {
            if ($vaParte) {
                prepararParte($id);
            } elseif ($tipo === 'tarifa_plana') {
                query('UPDATE fm_lineas SET fm_registro = :r, numero = :n, tipo_actuacion = :a WHERE fichaje_id = :f AND bono_id = 0',
                    [':r' => $elegida['registro'], ':n' => $elegida['numero'], ':a' => $actuacion, ':f' => $id]);
            }
            if ($aviso = anotarEnFm($id)) {
                flash('warning', $aviso);
                redirect('fichaje_cierre.php?' . http_build_query(['id' => $id, 'volver' => $volver, 'tipo' => $tipo]));
            }
            $vaParte || flash('success', 'Horas anotadas en FileMaker.');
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
$habia = array_sum(array_column($prev['reparto'], 'saldo'));   // antes de esta intervención
$seg = strtotime($f['fin']) - strtotime($f['inicio']);
// Bono que la app vio abierto y ya se ha acabado: se ofrece crear otro, aunque lo propuesto sea el parte
$acabado = $fm && !$cobro['bonos'] && !$cobro['tarifa']
    ? query('SELECT codigo FROM bonos b WHERE cliente_id = :c AND ' . sqlBonoValido('b') . ' ORDER BY ' . sqlUltimoBono('b') . ' LIMIT 1', [':c' => $cid])->fetchColumn() : false;
$explica = [
    'facturable'   => $fm && !$cobro['bonos'] && !$cobro['tarifa'] && $avisoFm === null && !$avisoTarifa
                      ? 'No tiene bono ni tarifa plana: ' . ($escribe && !$f['facturado'] ? 'se crea su parte en FileMaker, pendiente de facturar.' : 'va como parte y queda pendiente de facturar.') : 'Queda pendiente de facturar.',
    'garantia'     => $fm ? 'Sin coste para el cliente. No gasta horas de bono ni de tarifa plana.' : 'Cuenta como tiempo trabajado, sin coste para el cliente.',
    'tarifa_plana' => $tarifa,
    'bono'         => $habia > 0 ? 'Tenía ' . horasMin($habia) . ' antes de esta intervención.'
                      : ($cobro['bonos'] ? 'Su bono está agotado.' : ($acabado ? "Su último bono, el $acabado, está acabado." . ($escribe ? ' Se puede crear otro.' : '') : ($fm ? 'No tiene ningún bono abierto en FileMaker.' : 'Este cliente todavía no tiene ningún bono.'))),
];
// Se enseña lo que corresponde al cliente; el resto queda plegado, por si hay una excepción
$principales = $fm ? array_keys(array_filter([
    'facturable'   => !$cobro['bonos'] && !$cobro['tarifa'],
    'tarifa_plana' => $cobro['tarifa'],
    'bono'         => $cobro['bonos'] > 0 || $acabado,
    'garantia'     => true,
])) : array_keys(TIPOS_FICHAJE);
if ($tipo !== '' && !in_array($tipo, $principales, true)) {
    array_unshift($principales, $tipo);
}
$grupos = array_filter([$principales, array_diff(array_keys(TIPOS_FICHAJE), $principales)]);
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

  <?php if ($bloqueada): ?>
    <div class="alert alert-warning conexion-fin"><span><?= e($avisoFm === null || $avisoFm === AVISO_SIN_VINCULO ? AVISO_SIN_VINCULO : "$avisoFm Este cliente aún no está sincronizado: el tiempo se guarda, pero todavía no se puede facturar.") ?></span>
      <a class="btn btn-sm" href="clientes_sincronizar.php?<?= e(http_build_query(['id' => $cid, 'volver' => "fichaje_cierre.php?id=$id&volver=" . urlencode($volver)])) ?>"><?= icon('repeat') ?> Sincronizar</a></div>
  <?php elseif ($avisoFm !== null): ?>
    <div class="alert alert-warning"><?= e($avisoFm) ?></div>
  <?php endif; ?>
  <?php if ($avisoTarifa): ?><div class="alert alert-warning">No se ha podido leer la tarifa plana de FileMaker. Comprueba la conexión antes de confirmar.</div><?php endif; ?>
  <form method="post" class="form cierre-form" id="cierre-form">
    <?= csrfField() ?>
    <div class="field">
      <label for="motivo">Motivo de la intervención</label>
      <textarea id="motivo" name="motivo" rows="2" maxlength="500"><?= e($motivo) ?></textarea>
      <?php if (isset($errores['motivo'])): ?><small class="error"><?= e($errores['motivo']) ?></small><?php endif; ?>
    </div>
    <div class="field">
      <label for="descripcion">Trabajo efectuado</label>
      <textarea id="descripcion" name="descripcion" rows="5" required <?= $trabajo === '' ? 'autofocus' : '' ?> placeholder="Describe lo que se ha hecho…"><?= e($trabajo) ?></textarea>
      <?php if (isset($errores['trabajo'])): ?><small class="error"><?= e($errores['trabajo']) ?></small><?php endif; ?>
    </div>
    <?php if (!$bloqueada): ?>
    <fieldset>
      <legend>¿Cómo se cobra esta intervención?</legend>
      <?php if ($dobles): ?><p class="hint">Este cliente tiene bono y tarifa plana. Elige dónde se anota.</p><?php endif; ?>
      <?php foreach ($grupos as $i => $grupo): ?>
      <?php if ($i): ?><details class="otras"><summary>Cobrarla de otra forma</summary><?php endif; ?>
      <div class="opciones">
        <?php foreach ($grupo as $k): $nombre = TIPOS_FICHAJE[$k]; ?>
          <label class="opcion">
            <input type="radio" name="tipo" value="<?= e($k) ?>" required <?= $tipo === $k ? 'checked' : '' ?>>
            <span><strong><?= e($nombre) ?></strong><small><?= e($explica[$k]) ?></small></span>
          </label>
        <?php endforeach; ?>
      </div>
      <?php if ($i): ?></details><?php endif; ?>
      <?php endforeach; ?>
      <?php if (isset($errores['tipo'])): ?><small class="error"><?= e($errores['tipo']) ?></small><?php endif; ?>
    </fieldset>

    <?php if ($fm): ?>
    <fieldset class="panel-bono" data-panel="garantia">
      <p class="pregunta">¿Crear un parte de esta garantía?</p>
      <div class="opciones">
        <label class="opcion">
          <input type="radio" name="con_parte" value="1" required <?= $conParte === '1' ? 'checked' : '' ?>>
          <span><strong>Sí, que quede reflejado</strong><small>Facturado, en garantía y con total 0.<?= $escribe ? '' : ' Queda apuntado aquí; créalo en FileMaker.' ?></small></span>
        </label>
        <label class="opcion">
          <input type="radio" name="con_parte" value="0" required <?= $conParte === '0' ? 'checked' : '' ?>>
          <span><strong>No, sin parte</strong><small>Solo se guarda en esta aplicación.</small></span>
        </label>
      </div>
      <?php if (isset($errores['parte'])): ?><small class="error"><?= e($errores['parte']) ?></small><?php endif; ?>
    </fieldset>
    <?php endif; ?>
    <?php if ($fm): ?>
    <fieldset class="panel-bono" data-panel="facturable garantia" data-parte>
      <p class="pregunta">¿Dónde ha sido la intervención?</p>
      <div class="opciones tres">
        <?php foreach (LUGARES_PARTE as $k => $nombre): ?>
          <label class="opcion">
            <input type="radio" name="lugar" value="<?= e($k) ?>" required <?= $lugar === $k ? 'checked' : '' ?>>
            <span><strong><?= e($nombre) ?></strong></span>
          </label>
        <?php endforeach; ?>
      </div>
      <?php if (isset($errores['lugar'])): ?><small class="error"><?= e($errores['lugar']) ?></small><?php endif; ?>
      <fieldset class="panel-campo" data-panel="facturable" data-lugar="domicilio">
        <div class="field">
          <label for="salida">Precio de la salida</label>
          <div class="input-suffix"><input id="salida" name="salida" value="<?= e($salidaTxt) ?>" inputmode="decimal" required><span>€</span></div>
          <?php if (isset($errores['salida'])): ?><small class="error"><?= e($errores['salida']) ?></small><?php endif; ?>
        </div>
      </fieldset>
      <fieldset class="panel-campo ancho" data-panel="garantia" data-lugar="domicilio"><p class="hint">En garantía, la salida va a 0 €.</p></fieldset>
    </fieldset>
    <?php endif; ?>
    <?php if ($pedirTecnico): ?>
    <fieldset class="panel-campo ancho" data-panel="tarifa_plana bono<?= $f['facturado'] ? '' : ' facturable' ?> garantia" data-parte>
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
      <div class="field">
        <label for="actuacion">Tipo de actuación</label>
        <select id="actuacion" name="actuacion">
          <?php foreach (FM_ACTUACIONES as $a): ?><option <?= $a === $actuacion ? 'selected' : '' ?>><?= e($a) ?></option><?php endforeach; ?>
        </select>
      </div>
    </fieldset>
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
      <?php if ($prev['falta'] > 0 && $prev['otros']): ?>
        <p class="hint">Se usa siempre el último bono. <?= count($prev['otros']) === 1 ? 'Sigue abierto otro anterior' : 'Siguen abiertos otros anteriores' ?>:
          <?= e(implode(', ', array_map(fn ($b) => "{$b['codigo']} con " . horasMin(saldoBono($b)), $prev['otros']))) ?>.</p>
      <?php endif; ?>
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
        <label for="coste_hora">Coste por hora <span class="muted">(opcional<?= $escribe ? '; vacío, el de FileMaker' : '' ?>)</span></label>
        <div class="input-suffix"><input id="coste_hora" name="coste_hora" value="<?= e($costeTxt) ?>" inputmode="decimal" placeholder="0,00"><span>€/h</span></div>
        <?php if (isset($errores['coste'])): ?><small class="error"><?= e($errores['coste']) ?></small><?php endif; ?>
      </div>
    </fieldset>

    <?php endif; ?>
    <div class="form-actions">
      <a href="fichaje_form.php?id=<?= $id ?>" class="btn btn-ghost"><?= icon('edit') ?> Corregir horas</a>
      <button class="btn btn-primary" <?= $trabajo === '' || ($preguntar && $tipo === 'bono') ? '' : 'autofocus' ?>><?= $bloqueada ? icon('save') . ' Guardar y cerrar más tarde' : icon('check') . ' Confirmar' ?></button>
    </div>
  </form>
</section>
<?php require __DIR__ . '/../templates/footer.php';

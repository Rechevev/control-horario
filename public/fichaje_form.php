<?php
/**
 * Crear un fichaje a mano o editar uno existente (hora de inicio/fin incluidas).
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

$editar = isset($_GET['id']);
$f = $editar
    ? requireOwned('fichajes', $_GET['id'])          // 404 si no es suyo
    : ['cliente_id' => null, 'proyecto_id' => null, 'motivo' => '', 'descripcion' => '', 'coste_hora' => null, 'facturado' => 0, 'tipo' => '', 'personal' => 0,
       'inicio' => date('Y-m-d H:00:00', strtotime('-1 hour')), 'fin' => date('Y-m-d H:00:00'), 'usuario_id' => currentUserId()];

$cli = $f['cliente_id'] ? cliente((int) $f['cliente_id']) : null;
$pro = $f['proyecto_id'] ? proyecto((int) $f['proyecto_id']) : null;
$v = [
    'usuario_id'      => (int) $f['usuario_id'],
    'cliente_id'      => $cli['id'] ?? '',
    'cliente_nombre'  => $cli['nombre'] ?? '',
    'proyecto_id'     => $pro['id'] ?? '',
    'proyecto_nombre' => $pro['nombre'] ?? '',
    'inicio'          => datetimeLocal($f['inicio']),
    'fin'             => datetimeLocal($f['fin']),
    'coste_hora'      => decimalInput($f['coste_hora']),
    'motivo'          => $f['motivo'] ?? '',
    'descripcion'     => $f['descripcion'] ?? '',
    'facturado'       => (bool) $f['facturado'],
    'tipo'            => $f['tipo'],
    'personal'        => (bool) $f['personal'],
];
$enMarcha = $editar && $f['fin'] === null;
$errores = [];

if (isPost()) {
    foreach (['cliente_id', 'cliente_nombre', 'proyecto_id', 'proyecto_nombre', 'inicio', 'fin', 'coste_hora', 'motivo', 'descripcion', 'tipo'] as $k) {
        $v[$k] = input($k);
    }
    $v['facturado'] = isset($_POST['facturado']);
    $v['personal'] = input('ambito') === 'personal';
    // Usuario normal: siempre él mismo. Admin: puede asignar el fichaje a otra persona.
    $v['usuario_id'] = ownerIdForWrite(intParam($_POST, 'usuario_id'));

    $inicio = parseDatetimeLocal($v['inicio']);
    $fin    = $v['fin'] !== '' ? parseDatetimeLocal($v['fin']) : null;
    $coste  = parseDecimal($v['coste_hora']);

    if (!$inicio) {
        $errores['inicio'] = 'Indica la fecha y hora de inicio.';
    }
    if ($v['fin'] !== '' && !$fin) {
        $errores['fin'] = 'La hora de fin no es válida.';
    } elseif (!$fin && !$enMarcha) {
        $errores['fin'] = 'Indica la hora de fin.';
    } elseif ($fin && $inicio && $fin <= $inicio) {
        $errores['fin'] = 'El fin debe ser posterior al inicio.';
    }
    if ($inicio && $inicio > ahora()) {
        $errores['inicio'] = 'El inicio no puede estar en el futuro.';
    }
    if ($coste === false) {
        $errores['coste_hora'] = 'Escribe un importe válido, por ejemplo 45,00.';
    }
    if ($v['personal'] && $v['usuario_id'] !== currentUserId()) {
        $errores['ambito'] = 'Solo puedes marcar como personales tus propios fichajes.';
    }
    if (!$editar && $v['motivo'] === '' && !$v['personal']) {
        $errores['motivo'] = 'Indica el motivo de la intervención.';
    } elseif (mb_strlen($v['motivo']) > 500) {
        $errores['motivo'] = 'El motivo es demasiado largo (500 caracteres como mucho).';
    }
    if (!$editar && $v['descripcion'] === '' && !$v['personal']) {
        $errores['descripcion'] = 'Indica el trabajo efectuado.';
    }
    if (trim($v['cliente_nombre']) === '' && !$v['personal']) {
        $errores['cliente'] = 'Indica el cliente.';
    }

    if (!$errores) {
        $clienteId  = resolverCliente(intParam($_POST, 'cliente_id'), $v['cliente_nombre'], $v['personal']);
        $proyectoId = resolverProyecto($clienteId, intParam($_POST, 'proyecto_id'), $v['proyecto_nombre'], $coste);
        if ($coste === null && $proyectoId && !$editar) {
            $t = proyecto($proyectoId)['coste_hora'];
            $coste = $t !== null ? (float) $t : null;
        }
        completarTarifaProyecto($proyectoId, $coste);
        $cobro = $editar || !$fin || $v['personal'] ? null : detectarCobro($clienteId);      // al añadirlo se mira en FileMaker
        $tipo = $v['personal'] ? 'facturable' : tipoPost($clienteId, $editar);
        if ($editar && fichajeAnotado((int) $f['id']) && ($v['personal'] || $tipo !== $f['tipo'] || $clienteId !== (int) $f['cliente_id'] || !$fin
            || (int) $v['usuario_id'] !== (int) $f['usuario_id'] || substr($inicio, 0, 10) !== substr($f['inicio'], 0, 10)
            || segundosFacturables(strtotime($fin) - strtotime($inicio)) !== segundosFacturables(strtotime($f['fin']) - strtotime($f['inicio'])))) {
            flash('warning', AVISO_ANOTADO);
            redirect('fichaje_form.php?id=' . (int) $f['id']);
        }
        if ($v['facturado'] && !puedeFacturarse($clienteId, $v['personal'], $editar ? $f : null)) {
            $v['facturado'] = $editar && $f['facturado'];
        }
        $facturado = facturadoSegunTipo($tipo, $v['facturado'], $editar ? $f : null);
        $datos = [
            ':pe' => (int) $v['personal'], ':t' => $tipo, ':u' => $v['usuario_id'], ':c' => $clienteId, ':p' => $proyectoId, ':mo' => $v['motivo'] ?: null, ':d' => $v['descripcion'] ?: null,
            ':i' => $inicio, ':fin' => $fin, ':ch' => $coste, ':fa' => $facturado, ':fa2' => $facturado,
        ];
        if ($editar) {
            [$guard, $gp] = writeGuard();
            query(
                "UPDATE fichajes SET exceso_aparte = IF(tipo = :t0 AND cliente_id = :c0, exceso_aparte, 0), tipo = :t, por_cerrar = IF(:pe0 = 1, 0, por_cerrar), personal = :pe,
                        usuario_id = :u, cliente_id = :c, proyecto_id = :p, motivo = :mo, descripcion = :d, inicio = :i, fin = :fin,
                        coste_hora = :ch, facturado = :fa, facturado_en = IF(:fa2 = 1, COALESCE(facturado_en, CURDATE()), NULL)
                  WHERE id = :id $guard",
                $datos + [':id' => $f['id'], ':t0' => $tipo, ':c0' => $clienteId, ':pe0' => (int) $v['personal']] + $gp
            );
            $id = (int) $f['id'];
            flash('success', 'Fichaje actualizado.');
        } else {
            query(
                'INSERT INTO fichajes (usuario_id, personal, cliente_id, proyecto_id, tipo, motivo, descripcion, inicio, fin, coste_hora, facturado, facturado_en)
                 VALUES (:u, :pe, :c, :p, :t, :mo, :d, :i, :fin, :ch, :fa, IF(:fa2 = 1, CURDATE(), NULL))',
                $datos
            );
            $id = (int) db()->lastInsertId();
            flash('success', 'Fichaje añadido.');
        }
        $falta = repartirEnBonos($id);
        if ($v['personal']) {
            redirect('fichajes.php?ambito=personal');
        }
        if (dejarPorCerrar($id)) {
            flash('warning', AVISO_SIN_VINCULO);
            redirect('fichajes.php');
        }
        if ($editar && $f['por_cerrar'] && $fin) {
            redirect("fichaje_cierre.php?id=$id&volver=fichajes.php");      // su cliente ya está en FileMaker
        }
        if ($falta > 0 && !query('SELECT facturado OR exceso_aparte FROM fichajes WHERE id = :id', [':id' => $id])->fetchColumn()) {
            redirect("fichaje_cierre.php?id=$id&volver=fichajes.php");      // no cabe en el bono: hay que decidir
        }
        if ($cobro && tieneAmbos($cobro) && $tipo !== 'garantia') {
            redirect("fichaje_cierre.php?id=$id&volver=fichajes.php");      // tiene bono y tarifa plana: hay que elegir
        }
        if (fmActivo() && $fin && $tipo === 'garantia' && ($f['con_parte'] ?? null) === null) {
            redirect("fichaje_cierre.php?id=$id&volver=fichajes.php");      // falta decidir si lleva parte
        }
        if (fmActivo() && !$editar && $fin && $tipo === 'facturable' && !$facturado) {
            redirect("fichaje_cierre.php?id=$id&volver=fichajes.php");      // va a un parte: falta el lugar
        }
        if (fmEscribe() && $fin && in_array($tipo, ['bono', 'tarifa_plana'], true) && !fichajeAnotado($id)) {
            redirect("fichaje_cierre.php?id=$id&volver=fichajes.php");      // falta anotarlo en FileMaker
        }
        redirect('fichajes.php');
    }
}

$total = $pro ? totalProyecto((int) $pro['id']) : null;
$ambitoPersonal = $v['personal'];
$cobroSel = (int) $v['cliente_id'] && !$ambitoPersonal ? cobroCliente((int) $v['cliente_id']) : [];
$tipoAuto = !$editar;
$tipoSel = $editar || $v['tipo'] === 'garantia' ? $v['tipo'] : ($cobroSel['tipo'] ?? '');
$pageTitle = $editar ? 'Editar fichaje' : 'Añadir fichaje a mano';
require __DIR__ . '/../templates/header.php';
?>
<section class="card narrow">
  <form method="post" class="form" id="timer-form">
    <?= csrfField() ?>

    <?php if (isAdmin()): ?>
      <div class="field">
        <label for="usuario_id">Usuario</label>
        <select id="usuario_id" name="usuario_id">
          <?php foreach (userOptions(false) as $id => $nombre): ?>
            <option value="<?= (int) $id ?>" <?= $v['usuario_id'] === (int) $id ? 'selected' : '' ?>><?= e($nombre) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    <?php endif; ?>

    <?php require __DIR__ . '/../templates/campo_ambito.php'; ?>
    <?php if (isset($errores['ambito'])): ?><small class="error"><?= e($errores['ambito']) ?></small><?php endif; ?>

    <div class="grid-2">
      <div class="field">
        <label for="cliente_nombre">Cliente</label>
        <div class="combo" data-combo="clientes" <?= fmActivo() ? 'data-fm' : '' ?> data-endpoint="api.php?accion=clientes">
          <input id="cliente_nombre" name="cliente_nombre" value="<?= e($v['cliente_nombre']) ?>" placeholder="Escribe para buscar…"
                 autocomplete="off" required data-obligatorio role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="lista-clientes">
          <input type="hidden" name="cliente_id" value="<?= e((string) $v['cliente_id']) ?>">
          <ul class="combo-list" id="lista-clientes" role="listbox" hidden></ul>
        </div>
        <?php if (isset($errores['cliente'])): ?><small class="error"><?= e($errores['cliente']) ?></small><?php endif; ?>
      </div>
      <div class="field">
        <label for="proyecto_nombre">Proyecto <span class="muted">(opcional)</span></label>
        <div class="combo" data-combo="proyectos" data-endpoint="api.php?accion=proyectos">
          <input id="proyecto_nombre" name="proyecto_nombre" value="<?= e($v['proyecto_nombre']) ?>" placeholder="Sin proyecto"
                 autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="lista-proyectos">
          <input type="hidden" name="proyecto_id" value="<?= e((string) $v['proyecto_id']) ?>">
          <ul class="combo-list" id="lista-proyectos" role="listbox" hidden></ul>
        </div>
        <div class="project-total" data-project-total <?= ($total && $total['segundos'] > 0) ? '' : 'hidden' ?>>
          <?= icon('clock') ?><span>Total del proyecto: <strong data-project-hours><?= $total ? e(duracion($total['segundos'])) : '' ?></strong></span>
          <small class="muted">todos los usuarios</small>
        </div>
      </div>
    </div>

    <div class="grid-2">
      <div class="field">
        <label for="inicio">Inicio</label>
        <input type="datetime-local" id="inicio" name="inicio" value="<?= e($v['inicio']) ?>" required>
        <?php if (isset($errores['inicio'])): ?><small class="error"><?= e($errores['inicio']) ?></small><?php endif; ?>
      </div>
      <div class="field">
        <label for="fin">Fin</label>
        <input type="datetime-local" id="fin" name="fin" value="<?= e($v['fin']) ?>" <?= $enMarcha ? '' : 'required' ?>>
        <?php if ($enMarcha): ?><small class="hint">Déjalo vacío para que el temporizador siga en marcha.</small><?php endif; ?>
        <?php if (isset($errores['fin'])): ?><small class="error"><?= e($errores['fin']) ?></small><?php endif; ?>
      </div>
    </div>

    <?php require __DIR__ . '/../templates/campo_tipo.php'; ?>

    <div class="grid-2">
      <div class="field" data-tipos="facturable bono" <?= in_array($tipoSel, ['', 'facturable', 'bono'], true) ? '' : 'hidden' ?>>
        <label for="coste_hora">Coste por hora <span class="muted">(opcional)</span></label>
        <div class="input-suffix">
          <input id="coste_hora" name="coste_hora" value="<?= e($v['coste_hora']) ?>" inputmode="decimal" placeholder="0,00">
          <span>€/h</span>
        </div>
        <?php if (isset($errores['coste_hora'])): ?><small class="error"><?= e($errores['coste_hora']) ?></small><?php endif; ?>
      </div>
      <div class="field field-switch" data-tipos="facturable" <?= in_array($tipoSel, ['', 'facturable'], true) ? '' : 'hidden' ?>>
        <label class="switch">
          <input type="checkbox" name="facturado" value="1" <?= $v['facturado'] ? 'checked' : '' ?>>
          <span></span> Facturado
        </label>
      </div>
    </div>

    <div class="field">
      <label for="motivo">Motivo de la intervención</label>
      <textarea id="motivo" name="motivo" rows="2" maxlength="500" <?= $editar ? '' : 'required data-obligatorio' ?>><?= e($v['motivo']) ?></textarea>
      <?php if (isset($errores['motivo'])): ?><small class="error"><?= e($errores['motivo']) ?></small><?php endif; ?>
    </div>
    <div class="field">
      <label for="descripcion">Trabajo efectuado</label>
      <textarea id="descripcion" name="descripcion" rows="7" <?= $editar ? '' : 'required data-obligatorio' ?>><?= e($v['descripcion']) ?></textarea>
      <?php if (isset($errores['descripcion'])): ?><small class="error"><?= e($errores['descripcion']) ?></small><?php endif; ?>
    </div>

    <div class="form-actions">
      <a href="fichajes.php" class="btn btn-ghost">Cancelar</a>
      <button class="btn btn-primary"><?= $editar ? 'Guardar cambios' : 'Añadir fichaje' ?></button>
    </div>
  </form>
</section>
<?php require __DIR__ . '/../templates/footer.php';

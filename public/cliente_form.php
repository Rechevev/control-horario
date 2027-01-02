<?php
/**
 * Alta de cliente (cualquier usuario) y edición + proyectos (solo admin, o el dueño si es personal).
 * Con FileMaker, el nombre de los clientes laborales es el que tienen allí.
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

$editar = isset($_GET['id']);
if ($editar) {
    $c = cliente((int) (intParam($_GET, 'id') ?? 0)) ?? abort(404, 'El cliente no existe.');
    if ($c['personal_de'] === null) {
        requireAdmin();
    }
} else {
    $c = ['nombre' => '', 'nif' => '', 'email' => '', 'telefono' => '', 'notas' => '', 'activo' => 1,
          'tipo_habitual' => null, 'cuota_mensual' => null, 'fm_id' => null,
          'personal_de' => ($_POST['ambito'] ?? $_GET['ambito'] ?? '') === 'personal' ? currentUserId() : null];
}
$personal = $c['personal_de'] !== null;
$conFm = fmActivo() && !$personal;
$volverA = $personal ? 'clientes.php?ambito=personal' : 'clientes.php';
$errores = [];

if (isPost() && input('accion') === 'borrar' && $editar) {
    $usos = (int) query('SELECT COUNT(*) FROM fichajes WHERE cliente_id = :c', [':c' => $c['id']])->fetchColumn();
    if ($usos > 0) {
        flash('warning', "No se puede eliminar: tiene $usos fichajes. Desactívalo para que no aparezca en el buscador.");
        redirect('cliente_form.php?id=' . (int) $c['id']);
    }
    if (query('SELECT 1 FROM bonos WHERE cliente_id = :c LIMIT 1', [':c' => $c['id']])->fetchColumn()) {
        flash('warning', 'No se puede eliminar: tiene bonos. Desactívalo para que no aparezca en el buscador.');
        redirect('cliente_form.php?id=' . (int) $c['id']);
    }
    query('DELETE FROM proyectos WHERE cliente_id = :c', [':c' => $c['id']]);
    query('DELETE FROM clientes WHERE id = :c', [':c' => $c['id']]);
    flash('success', 'Cliente eliminado.');
    redirect($volverA);
}

if (isPost() && input('accion') !== 'borrar') {
    $nombreFm = $conFm && $c['fm_id'] !== null ? $c['nombre'] : null;
    foreach (['nombre', 'nif', 'email', 'telefono', 'notas'] as $k) {
        $c[$k] = input($k);
    }
    $c['nombre'] = preg_replace('/\s+/u', ' ', $c['nombre']);
    $c['nif'] = mb_strtoupper(str_replace([' ', '-', '.'], '', $c['nif']));
    if ($personal) {
        $c['activo'] = !$editar || isset($_POST['activo']) ? 1 : 0;
    } elseif (isAdmin()) {
        $c['activo'] = isset($_POST['activo']) ? 1 : 0;
        $c['tipo_habitual'] = fmActivo() ? $c['tipo_habitual'] : (isset(TIPOS_FICHAJE[input('tipo_habitual')]) ? input('tipo_habitual') : null);
        $cuota = parseDecimal(input('cuota_mensual'));
        if ($cuota === false) {
            $errores['cuota_mensual'] = 'Escribe un importe válido, por ejemplo 120,00.';
        } else {
            $c['cuota_mensual'] = $cuota;
        }
        if (fmActivo()) {
            $fmId = input('fm_id') === '' ? null : intParam($_POST, 'fm_id');
            if ($fmId !== null && $fmId !== (int) $c['fm_id']) {
                try {
                    $fmNombre = fmNombreCliente($fmId);
                    if ($fmNombre === null) {
                        $errores['fm_id'] = 'No hay ningún cliente con ese número en FileMaker.';
                    } elseif (query('SELECT 1 FROM clientes WHERE fm_id = :f AND id <> :c', [':f' => $fmId, ':c' => $c['id'] ?? 0])->fetchColumn()) {
                        $errores['fm_id'] = 'Ese número ya es de otro cliente de la aplicación. Para unirlos, usa «Sincronizar».';
                    } else {
                        $nombreFm = $fmNombre;
                        flash('success', "Es «{$fmNombre}» en FileMaker.");
                    }
                } catch (FileMakerError $ex) {
                    $errores['fm_id'] = 'No se ha podido comprobar en FileMaker. ' . $ex->getMessage();
                }
            } elseif ($fmId === null && input('fm_id') !== '') {
                $errores['fm_id'] = 'Escribe el número del cliente, por ejemplo 125.';
            }
            $c['fm_id'] = $fmId;
        }
    }

    if ($nombreFm !== null && $c['fm_id'] !== null) {
        $c['nombre'] = $nombreFm;                       // manda el de FileMaker
    }
    if ($c['nombre'] === '' || mb_strlen($c['nombre']) > 190) {
        $errores['nombre'] = 'Indica el nombre (máx. 190 caracteres).';
    } elseif ($c['fm_id'] === null) {
        $dup = query('SELECT c.id FROM clientes c WHERE c.nombre = :n AND c.id <> :id AND ' . sqlClienteAmbito($personal, 'c'), [':n' => $c['nombre'], ':id' => $c['id'] ?? 0])->fetchColumn();
        if ($dup && !$editar && cliente((int) $dup)['archivado']) {
            desarchivarCliente((int) $dup);
            flash('success', 'Este cliente ya tenía trabajos hechos: vuelve a la lista con ellos.');
            redirect($volverA);
        }
        if ($dup) {
            $errores['nombre'] = 'Ya existe un cliente con ese nombre.';
        }
    }
    if ($c['email'] !== '' && !filter_var($c['email'], FILTER_VALIDATE_EMAIL)) {
        $errores['email'] = 'El email no es válido.';
    }
    if (mb_strlen($c['nif']) > 20 || mb_strlen($c['telefono']) > 40) {
        $errores['nif'] = 'NIF o teléfono demasiado largos.';
    }

    if (!$errores) {
        $datos = [':n' => $c['nombre'], ':nif' => $c['nif'] ?: null, ':e' => $c['email'] ?: null,
                  ':t' => $c['telefono'] ?: null, ':no' => $c['notas'] ?: null, ':a' => (int) $c['activo'],
                  ':th' => $c['tipo_habitual'], ':cm' => $c['cuota_mensual'], ':fm' => $c['fm_id']];
        if ($editar) {
            query('UPDATE clientes SET nombre = :n, nif = :nif, email = :e, telefono = :t, notas = :no, activo = :a, archivado = IF(:a2 = 1, 0, archivado),
                    tipo_habitual = :th, cuota_mensual = :cm, fm_id = :fm WHERE id = :id',
                $datos + [':id' => $c['id'], ':a2' => (int) $c['activo']]);
            flash('success', 'Cliente actualizado.');
            redirect('cliente_form.php?id=' . (int) $c['id']);
        }
        query('INSERT INTO clientes (nombre, nif, email, telefono, notas, activo, tipo_habitual, cuota_mensual, fm_id, personal_de, creado_por)
               VALUES (:n, :nif, :e, :t, :no, :a, :th, :cm, :fm, :pe, :u)',
            $datos + [':pe' => $c['personal_de'], ':u' => currentUserId()]);
        $id = (int) db()->lastInsertId();
        flash('success', 'Cliente creado.');
        $destino = isAdmin() || $personal ? "cliente_form.php?id=$id" : 'clientes.php';
        try {
            if ($conFm && $c['fm_id'] === null && fmIdCliente($id) === null) {
                redirect('clientes_sincronizar.php?' . http_build_query(['id' => $id, 'volver' => $destino]));     // aún no está en FileMaker
            }
        } catch (FileMakerError) {      // sin conexión: se sincroniza más tarde
        }
        redirect($destino);
    }
}

$proyectos = $editar ? query(
    'SELECT p.*, COALESCE(SUM(TIMESTAMPDIFF(SECOND, f.inicio, f.fin)), 0) AS segundos, COUNT(DISTINCT f.usuario_id) AS usuarios
       FROM proyectos p
  LEFT JOIN fichajes f ON f.proyecto_id = p.id AND f.fin IS NOT NULL
      WHERE p.cliente_id = :c
      GROUP BY p.id
      ORDER BY p.activo DESC, p.nombre',
    [':c' => $c['id']]
)->fetchAll() : [];

$sinSelector = true;
$pageTitle = $editar ? $c['nombre'] : 'Nuevo cliente';
require __DIR__ . '/../templates/header.php';
?>
<div class="<?= $editar ? 'grid-2 grid-wide' : '' ?>">
<section class="card <?= $editar ? '' : 'narrow' ?>">
  <div class="card-head"><h3>Datos del cliente</h3>
    <?php if ($editar && !$personal): ?><a href="bonos.php?cliente=<?= (int) $c['id'] ?>&estado=todos" class="btn btn-sm"><?= icon('ticket') ?> Bonos</a><?php endif; ?></div>
  <form method="post" class="form">
    <?= csrfField() ?>
    <?php if (!$editar): $ambitoPersonal = $personal; require __DIR__ . '/../templates/campo_ambito.php'; elseif ($personal): ?><p class="hint">Cliente personal: solo lo ves tú y no pasa por FileMaker.</p><?php endif; ?>
    <div class="field">
      <label for="nombre">Nombre o razón social</label>
      <input id="nombre" name="nombre" value="<?= e($c['nombre']) ?>" maxlength="190" required <?= $editar ? '' : 'autofocus' ?> <?= $conFm && $c['fm_id'] !== null ? 'readonly' : '' ?>>
      <?php if ($conFm && $c['fm_id'] !== null): ?><small class="hint">Es el de FileMaker. Si lo cambias allí, aquí se actualiza al sincronizar.</small><?php endif; ?>
      <?php if (isset($errores['nombre'])): ?><small class="error"><?= e($errores['nombre']) ?></small><?php endif; ?>
    </div>
    <div class="grid-2">
      <div class="field">
        <label for="nif">NIF / CIF</label>
        <input id="nif" name="nif" value="<?= e($c['nif']) ?>" maxlength="20">
        <?php if (isset($errores['nif'])): ?><small class="error"><?= e($errores['nif']) ?></small><?php endif; ?>
      </div>
      <div class="field">
        <label for="telefono">Teléfono</label>
        <input id="telefono" name="telefono" value="<?= e($c['telefono']) ?>" maxlength="40">
      </div>
    </div>
    <div class="field">
      <label for="email">Email</label>
      <input type="email" id="email" name="email" value="<?= e($c['email']) ?>" maxlength="190">
      <?php if (isset($errores['email'])): ?><small class="error"><?= e($errores['email']) ?></small><?php endif; ?>
    </div>
    <div class="field">
      <label for="notas">Notas</label>
      <textarea id="notas" name="notas" rows="3"><?= e($c['notas']) ?></textarea>
    </div>
    <?php if (isAdmin() && !$personal): ?>
      <div data-solo-laboral>
      <div class="grid-2">
        <?php if (!fmActivo()): ?><div class="field">
          <label for="tipo_habitual">Tipo habitual al fichar</label>
          <select id="tipo_habitual" name="tipo_habitual">
            <option value="">Automático (bono si tiene, si no facturable)</option>
            <?php foreach (TIPOS_FICHAJE as $k => $nombre): ?>
              <option value="<?= e($k) ?>" <?= $c['tipo_habitual'] === $k ? 'selected' : '' ?>><?= e($nombre) ?></option>
            <?php endforeach; ?>
          </select>
        </div><?php endif; ?>
        <div class="field">
          <label for="cuota_mensual">Cuota mensual <span class="muted">(tarifa plana)</span></label>
          <div class="input-suffix"><input id="cuota_mensual" name="cuota_mensual" value="<?= e(decimalInput($c['cuota_mensual'])) ?>" inputmode="decimal" placeholder="0,00"><span>€</span></div>
          <?php if (isset($errores['cuota_mensual'])): ?><small class="error"><?= e($errores['cuota_mensual']) ?></small><?php endif; ?>
        </div>
      </div>
      <?php if (fmActivo()): ?>
        <div class="field">
          <label for="fm_id">N.º de cliente en FileMaker</label>
          <input id="fm_id" name="fm_id" value="<?= e((string) $c['fm_id']) ?>" inputmode="numeric" placeholder="Se busca solo por el nombre">
          <?php if (isset($errores['fm_id'])): ?><small class="error"><?= e($errores['fm_id']) ?></small>
          <?php else: ?><small class="hint"><?php if ($editar && $c['fm_id'] === null): ?>Falta en FileMaker. <a href="clientes_sincronizar.php?id=<?= (int) $c['id'] ?>&volver=<?= urlencode('cliente_form.php?id=' . (int) $c['id']) ?>">Sincronizar</a><?php else: ?>Es lo que une este cliente con el de FileMaker.<?php endif; ?></small><?php endif; ?>
        </div>
      <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php if (isAdmin() || $editar): ?>
      <label class="switch"><input type="checkbox" name="activo" value="1" <?= $c['activo'] ? 'checked' : '' ?>><span></span> Activo (aparece en el buscador del temporizador)</label>
    <?php endif; ?>
    <div class="form-actions">
      <a href="<?= e($volverA) ?>" class="btn btn-ghost">Volver</a>
      <button class="btn btn-primary"><?= $editar ? 'Guardar cambios' : 'Crear cliente' ?></button>
    </div>
  </form>
  <?php if ($editar): ?>
    <form method="post" class="danger-zone" data-confirm="¿Eliminar el cliente «<?= e($c['nombre']) ?>» y sus proyectos?">
      <?= csrfField() ?>
      <input type="hidden" name="accion" value="borrar">
      <button class="btn btn-sm btn-ghost text-danger"><?= icon('trash') ?> Eliminar cliente</button>
      <small class="hint">Solo si no tiene fichajes.</small>
    </form>
  <?php endif; ?>
</section>

<?php if ($editar): ?>
<section class="card">
  <div class="card-head"><h3>Proyectos</h3><a href="fichajes.php?cliente=<?= (int) $c['id'] ?>&desde=" class="btn btn-sm"><?= icon('list') ?> Fichajes</a></div>
  <?php if (!$proyectos): ?>
    <p class="muted small">Este cliente no tiene proyectos. Los fichajes pueden ir sin proyecto.</p>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Proyecto</th><th class="right">€/h</th><th class="right">Total horas</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($proyectos as $p): ?>
          <tr class="<?= $p['activo'] ? '' : 'row-muted' ?>">
            <td><strong><?= e($p['nombre']) ?></strong><?php if (!$p['activo']): ?> <span class="badge">inactivo</span><?php endif; ?></td>
            <td class="right nowrap"><?= $p['coste_hora'] !== null ? e(dinero($p['coste_hora'])) : '<span class="muted">—</span>' ?></td>
            <td class="right nowrap" title="Suma de <?= (int) $p['usuarios'] ?> usuario(s)"><?= e(duracion($p['segundos'])) ?></td>
            <td class="right"><a href="proyecto_form.php?id=<?= (int) $p['id'] ?>" class="icon-btn" title="Editar"><?= icon('edit') ?></a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
  <form method="post" action="proyecto_form.php" class="inline-add">
    <?= csrfField() ?>
    <input type="hidden" name="cliente_id" value="<?= (int) $c['id'] ?>">
    <input name="nombre" placeholder="Nuevo proyecto…" maxlength="190" required aria-label="Nombre del proyecto">
    <div class="input-suffix sm"><input name="coste_hora" inputmode="decimal" placeholder="€/h" aria-label="Coste por hora"><span>€/h</span></div>
    <button class="btn btn-primary btn-sm"><?= icon('plus') ?> Añadir</button>
  </form>
</section>
<?php endif; ?>
</div>
<?php require __DIR__ . '/../templates/footer.php';

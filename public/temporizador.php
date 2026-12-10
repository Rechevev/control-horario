<?php
/**
 * Pantalla principal: temporizador por cliente/proyecto.
 *  - Sin ?id: muestra el último temporizador en marcha del usuario o el formulario para iniciar uno.
 *  - ?id=N: ese fichaje (404 si no es suyo).  ?nuevo=1: formulario vacío aunque haya otros activos.
 */
require __DIR__ . '/../includes/bootstrap.php';
$usuario = requireLogin();
$uid = (int) $usuario['id'];

$activos = temporizadoresActivos($uid);

$f = null;
if (isset($_GET['id'])) {
    $f = requireOwned('fichajes', $_GET['id']);
    if ($f['fin'] !== null) {                 // ya terminado: se edita en el formulario completo
        redirect('fichaje_form.php?id=' . (int) $f['id']);
    }
} elseif ($activos && !isset($_GET['nuevo'])) {
    $f = requireOwned('fichajes', $activos[0]['id']);
}

$enMarcha = $f !== null;
if ($enMarcha) {
    $cli = cliente((int) $f['cliente_id']);
    $pro = $f['proyecto_id'] ? proyecto((int) $f['proyecto_id']) : null;
    $form = [
        'id'              => (int) $f['id'],
        'cliente_id'      => (int) $f['cliente_id'],
        'cliente_nombre'  => $cli['nombre'] ?? '',
        'proyecto_id'     => $pro['id'] ?? '',
        'proyecto_nombre' => $pro['nombre'] ?? '',
        'coste_hora'      => decimalInput($f['coste_hora']),
        'descripcion'     => $f['descripcion'] ?? '',
        'facturado'       => (bool) $f['facturado'],
    ];
    $segundos = max(0, time() - strtotime($f['inicio']));
    $total = $pro ? totalProyecto((int) $pro['id']) : null;
} else {
    // Valores devueltos tras un error de validación
    $prev = $_SESSION['temporizador_previo'] ?? [];
    unset($_SESSION['temporizador_previo']);
    $form = [
        'id'              => null,
        'cliente_id'      => $prev['cliente_id'] ?? '',
        'cliente_nombre'  => $prev['cliente_nombre'] ?? '',
        'proyecto_id'     => $prev['proyecto_id'] ?? '',
        'proyecto_nombre' => $prev['proyecto_nombre'] ?? '',
        'coste_hora'      => $prev['coste_hora'] ?? '',
        'descripcion'     => $prev['descripcion'] ?? '',
        'facturado'       => isset($prev['facturado']),
    ];
    $segundos = 0;
    $total = null;
}

// Trabajo de hoy del usuario (siempre el suyo: el temporizador es personal)
$hoy = date('Y-m-d');
$deHoy = query(
    'SELECT f.id, f.inicio, f.fin, f.facturado, c.nombre AS cliente, p.nombre AS proyecto,
            ' . sqlSegundos('f') . ' AS segundos
       FROM fichajes f
       JOIN clientes c ON c.id = f.cliente_id
  LEFT JOIN proyectos p ON p.id = f.proyecto_id
      WHERE f.usuario_id = :u AND f.inicio >= :d1 AND f.inicio < :d2
      ORDER BY f.inicio DESC',
    [':u' => $uid, ':d1' => $hoy, ':d2' => date('Y-m-d', strtotime('+1 day'))]
)->fetchAll();
$totalHoy = array_sum(array_column($deHoy, 'segundos'));

$sinSelector = true;     // pantalla personal: no aplica "Ver datos de"
$pageTitle = 'Temporizador';
require __DIR__ . '/../templates/header.php';
?>
<div class="timer-layout">
  <section class="card timer-card <?= $enMarcha ? 'is-running' : '' ?>">
    <form method="post" action="fichaje_accion.php" id="timer-form" class="form" <?= $enMarcha ? 'data-autosave' : '' ?>>
      <?= csrfField() ?>
      <?php if ($enMarcha): ?>
        <input type="hidden" name="id" value="<?= (int) $form['id'] ?>">
        <input type="hidden" name="con_datos" value="1">
      <?php endif; ?>

      <div class="clock-wrap">
        <span class="clock-state"><?= $enMarcha ? '<span class="pulse"></span>En marcha' : 'Listo para empezar' ?></span>
        <div class="clock" data-clock data-seconds="<?= (int) $segundos ?>" <?= $enMarcha ? 'data-running data-title' : '' ?>><?= hms($segundos) ?></div>
        <span class="clock-sub muted">
          <?= $enMarcha ? 'Iniciado ' . e(fecha($f['inicio'], 'd/m/Y \a \l\a\s H:i')) : 'Elige el cliente y pulsa Iniciar' ?>
        </span>
      </div>

      <div class="grid-2">
        <div class="field">
          <label for="cliente_nombre">Cliente</label>
          <div class="combo" data-combo="clientes" data-endpoint="api.php?accion=clientes">
            <input id="cliente_nombre" name="cliente_nombre" value="<?= e($form['cliente_nombre']) ?>" placeholder="Escribe para buscar…"
                   autocomplete="off" required role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="lista-clientes"
                   <?= $enMarcha ? '' : 'autofocus' ?>>
            <input type="hidden" name="cliente_id" value="<?= e((string) $form['cliente_id']) ?>">
            <ul class="combo-list" id="lista-clientes" role="listbox" hidden></ul>
          </div>
          <small class="hint">Si no existe, se creará al iniciar.</small>
        </div>

        <div class="field">
          <label for="proyecto_nombre">Proyecto <span class="muted">(opcional)</span></label>
          <div class="combo" data-combo="proyectos" data-endpoint="api.php?accion=proyectos">
            <input id="proyecto_nombre" name="proyecto_nombre" value="<?= e($form['proyecto_nombre']) ?>" placeholder="Sin proyecto"
                   autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="lista-proyectos">
            <input type="hidden" name="proyecto_id" value="<?= e((string) $form['proyecto_id']) ?>">
            <ul class="combo-list" id="lista-proyectos" role="listbox" hidden></ul>
          </div>
          <div class="project-total" data-project-total <?= ($total && $total['segundos'] > 0) ? '' : 'hidden' ?>>
            <?= icon('clock') ?>
            <span>Total del proyecto: <strong data-project-hours><?= $total ? e(duracion($total['segundos'])) : '' ?></strong></span>
            <small class="muted">todos los usuarios</small>
          </div>
        </div>
      </div>

      <div class="grid-2">
        <div class="field">
          <label for="coste_hora">Coste por hora <span class="muted">(opcional)</span></label>
          <div class="input-suffix">
            <input id="coste_hora" name="coste_hora" value="<?= e($form['coste_hora']) ?>" inputmode="decimal" placeholder="0,00">
            <span>€/h</span>
          </div>
          <small class="hint" data-importe data-tarifa="<?= TARIFA_BLOQUE_MIN ?>,<?= TARIFA_MINIMO_MIN ?>,<?= TARIFA_CORTESIA_MIN ?>" <?= $enMarcha && $form['coste_hora'] !== '' ? '' : 'hidden' ?>>A facturar hasta ahora: <strong data-importe-valor>—</strong></small>
        </div>
        <div class="field field-switch">
          <label class="switch">
            <input type="checkbox" name="facturado" value="1" <?= $form['facturado'] ? 'checked' : '' ?>>
            <span></span> Facturado
          </label>
        </div>
      </div>

      <div class="field">
        <label for="descripcion">Trabajo realizado</label>
        <textarea id="descripcion" name="descripcion" rows="7" placeholder="Describe la asistencia realizada…"><?= e($form['descripcion']) ?></textarea>
      </div>

      <div class="timer-actions">
        <span class="autosave muted" data-autosave-status></span>
        <?php if ($enMarcha): ?>
          <button class="btn btn-ghost" name="accion" value="guardar"><?= icon('save') ?> Guardar</button>
          <button class="btn btn-stop btn-lg" name="accion" value="detener"><?= icon('stop') ?> Detener</button>
        <?php else: ?>
          <button class="btn btn-start btn-lg" name="accion" value="iniciar"><?= icon('play') ?> Iniciar</button>
        <?php endif; ?>
      </div>
    </form>
  </section>

  <aside class="timer-side">
    <section class="card">
      <div class="card-head">
        <h3>Temporizadores activos</h3>
        <?php if ($enMarcha): ?><a href="temporizador.php?nuevo=1" class="btn btn-sm btn-primary"><?= icon('plus') ?> Nuevo</a><?php endif; ?>
      </div>
      <?php if (!$activos): ?>
        <p class="muted small">No tienes ningún temporizador en marcha.</p>
      <?php else: ?>
        <ul class="active-list">
          <?php foreach ($activos as $a): ?>
            <li class="<?= $enMarcha && (int) $a['id'] === (int) $form['id'] ? 'current' : '' ?>">
              <a href="temporizador.php?id=<?= (int) $a['id'] ?>" class="active-info">
                <strong><?= e($a['cliente']) ?></strong>
                <small class="muted"><?= e($a['proyecto'] ?? 'Sin proyecto') ?></small>
              </a>
              <span class="mini-clock" data-clock data-running data-seconds="<?= (int) $a['segundos'] ?>"><?= hms((int) $a['segundos']) ?></span>
              <form method="post" action="fichaje_accion.php">
                <?= csrfField() ?>
                <input type="hidden" name="accion" value="detener">
                <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                <button class="icon-btn danger" title="Detener"><?= icon('stop') ?></button>
              </form>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php if (count($activos) > 1): ?>
          <p class="hint">Tienes <?= count($activos) ?> temporizadores en marcha a la vez.</p>
        <?php endif; ?>
      <?php endif; ?>
    </section>

    <section class="card">
      <div class="card-head">
        <h3>Hoy <span class="muted">· <?= e(duracion($totalHoy)) ?></span></h3>
        <a href="exportar_ics.php?fecha=<?= e($hoy) ?>" class="btn btn-sm" title="Descargar el trabajo de hoy para Outlook (con recordatorio para lo pendiente de facturar)"><?= icon('calendar') ?> Outlook</a>
      </div>
      <?php if (!$deHoy): ?>
        <p class="muted small">Todavía no has fichado nada hoy.</p>
      <?php else: ?>
        <ul class="day-list">
          <?php foreach ($deHoy as $h): ?>
            <li>
              <a href="<?= $h['fin'] ? 'fichaje_form.php' : 'temporizador.php' ?>?id=<?= (int) $h['id'] ?>">
                <span class="day-time"><?= fecha($h['inicio'], 'H:i') ?>–<?= $h['fin'] ? fecha($h['fin'], 'H:i') : '…' ?></span>
                <span class="day-name"><?= e(etiquetaFichaje($h)) ?></span>
                <span class="day-dur"><?= e(duracion($h['segundos'])) ?></span>
              </a>
              <?php if ($h['fin']): ?>
                <form method="post" action="fichaje_accion.php">
                  <?= csrfField() ?>
                  <input type="hidden" name="accion" value="continuar">
                  <input type="hidden" name="id" value="<?= (int) $h['id'] ?>">
                  <button class="icon-btn" title="Continuar: nuevo temporizador con los mismos datos"><?= icon('repeat') ?></button>
                </form>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <div class="side-foot">
        <a href="fichajes.php?desde=<?= e($hoy) ?>&hasta=<?= e($hoy) ?>">Ver en el listado</a>
        <a href="fichaje_form.php">Añadir a mano</a>
      </div>
    </section>
  </aside>
</div>
<?php require __DIR__ . '/../templates/footer.php';

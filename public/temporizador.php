<?php
/**
 * Pantalla principal: temporizador por cliente/proyecto.
 *  - Sin ?id: muestra el último temporizador en marcha del usuario o el formulario para iniciar uno.
 *  - ?conexion=N: conexión de AnyDesk que espera cliente (el tiempo ya corre desde que empezó).
 *  - ?id=N: ese fichaje (404 si no es suyo).  ?nuevo=1: formulario vacío aunque haya otros activos.
 */
require __DIR__ . '/../includes/bootstrap.php';
$usuario = requireLogin();
$uid = (int) $usuario['id'];

$activos = temporizadoresActivos($uid);

$f = null;
$cx = null;                                   // conexión de AnyDesk pendiente de cliente
if (isset($_GET['conexion'])) {
    $cx = conexionPropia(intParam($_GET, 'conexion'));
    if (!$cx) {
        // Página que quedó abierta de antes de entrar o salir del modo de pruebas, o de otro usuario
        flash('warning', fmPruebas() ? 'Esa conexión de AnyDesk se apuntó en tus datos reales, no en la copia de pruebas. La tendrás en el temporizador al salir del modo de pruebas.'
            : 'Esa conexión de AnyDesk no está entre las tuyas. Si la hiciste en el modo de pruebas, se quedó en la copia.');
        redirect('temporizador.php');
    }
    if ($cx['fichaje_id']) {
        redirect('temporizador.php?id=' . (int) $cx['fichaje_id']);
    }
    if ($cx['descartada']) {
        redirect('temporizador.php');
    }
} elseif (isset($_GET['id'])) {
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
        'motivo'          => $f['motivo'] ?? '',
        'descripcion'     => $f['descripcion'] ?? '',
        'tipo'            => $f['tipo'],
        'personal'        => (bool) $f['personal'],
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
        'motivo'          => $prev['motivo'] ?? '',
        'tipo'            => isset(TIPOS_FICHAJE[$prev['tipo'] ?? '']) ? $prev['tipo'] : '',
        'facturado'       => isset($prev['facturado']),
        'personal'        => ($prev['ambito'] ?? '') === 'personal',
    ];
    $segundos = 0;
    $total = null;
}

$habitual = null;
if ($cx) {
    $segundos = max(0, ($cx['fin'] ? strtotime($cx['fin']) : time()) - strtotime($cx['inicio']));
    if ($form['cliente_nombre'] === '' && !$form['personal'] && ($habitual = clienteHabitual($cx['direccion'], $uid))) {
        $form['cliente_id'] = $habitual['id'];
        $form['cliente_nombre'] = $habitual['nombre'];
        $form['personal'] = $habitual['personal_de'] !== null;
    }
}
$ambitoPersonal = $form['personal'];
$cobroSel = (int) $form['cliente_id'] && !$ambitoPersonal ? cobroCliente((int) $form['cliente_id']) : [];
$tipoAuto = true;         // solo se pregunta facturable o garantía; el resto se detecta
$tipoSel  = $form['tipo'] === 'garantia' ? 'garantia' : ($cobroSel['tipo'] ?? '');
$cxFichaje = $enMarcha ? conexionesDeFichaje((int) $f['id']) : ['total' => 0, 'fin' => null];
$pendientes = conexionesPendientes($uid);
$porCerrar = fichajesPorCerrar($uid);

$corriendo = $enMarcha || ($cx && !$cx['fin']);
if ($enMarcha) {
    $estadoReloj = 'En marcha';
    $subReloj = 'Iniciado ' . fecha($f['inicio'], 'd/m/Y \a \l\a\s H:i');
} elseif ($cx) {
    $estadoReloj = $cx['fin'] ? 'Conexión terminada' : 'En marcha · falta el cliente';
    $subReloj = 'AnyDesk ' . direccionAnydesk($cx['direccion']) . ' · ' . fecha($cx['inicio'], 'd/m/Y H:i')
              . ($cx['fin'] ? '–' . fecha($cx['fin'], 'H:i') : '');
} else {
    $estadoReloj = 'Listo para empezar';
    $subReloj = 'Elige el cliente y pulsa Iniciar';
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
  <section class="card timer-card <?= $corriendo ? 'is-running' : '' ?>">
    <form method="post" action="fichaje_accion.php" id="timer-form" class="form" <?= $enMarcha ? 'data-autosave' : '' ?>>
      <?= csrfField() ?>
      <?php if ($enMarcha): ?>
        <input type="hidden" name="id" value="<?= (int) $form['id'] ?>">
        <input type="hidden" name="con_datos" value="1">
      <?php elseif ($cx): ?>
        <input type="hidden" name="conexion_id" value="<?= (int) $cx['id'] ?>">
      <?php endif; ?>

      <div class="clock-wrap">
        <span class="clock-state"><?= $corriendo ? '<span class="pulse"></span>' : '' ?><?= e($estadoReloj) ?></span>
        <div class="clock" data-clock data-seconds="<?= (int) $segundos ?>" <?= $corriendo ? 'data-running data-title' : '' ?>><?= hms($segundos) ?></div>
        <span class="clock-sub muted"><?= e($subReloj) ?></span>
      </div>

      <?php if ($cxFichaje['total'] > 0): ?>
        <div class="alert alert-warning conexion-fin" data-conexion-fin="fichaje=<?= (int) $f['id'] ?>" <?= $cxFichaje['fin'] ? '' : 'hidden' ?>>
          <span>La conexión de AnyDesk terminó a las <strong data-conexion-hora><?= e($cxFichaje['fin'] ? fecha($cxFichaje['fin'], 'H:i') : '') ?></strong> y el temporizador sigue en marcha.</span>
          <button class="btn btn-sm" form="form-conexion" name="accion" value="detener_conexion"><?= icon('stop') ?> Detener a esa hora</button>
        </div>
      <?php elseif ($cx && !$cx['fin']): ?>
        <div class="alert alert-warning conexion-fin" data-conexion-fin="id=<?= (int) $cx['id'] ?>" hidden>
          <span>La conexión terminó a las <strong data-conexion-hora></strong>. El fichaje se guardará con esa hora de fin.</span>
        </div>
      <?php endif; ?>

      <?php require __DIR__ . '/../templates/campo_ambito.php'; ?>

      <div class="grid-2">
        <div class="field">
          <label for="cliente_nombre">Cliente</label>
          <div class="combo" data-combo="clientes" <?= fmActivo() ? 'data-fm' : '' ?> data-endpoint="api.php?accion=clientes">
            <input id="cliente_nombre" name="cliente_nombre" value="<?= e($form['cliente_nombre']) ?>" placeholder="Escribe para buscar…"
                   autocomplete="off" required data-obligatorio role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="lista-clientes"
                   <?= $enMarcha || $habitual ? '' : 'autofocus' ?>>
            <input type="hidden" name="cliente_id" value="<?= e((string) $form['cliente_id']) ?>">
            <ul class="combo-list" id="lista-clientes" role="listbox" hidden></ul>
          </div>
          <small class="hint" <?= $habitual ? '' : 'data-solo-laboral' ?>><?= $habitual ? 'El de tu última conexión a este equipo. Cámbialo si no es correcto.' : (fmActivo() ? 'Si es nuevo, escribe su nombre y elige «Cliente nuevo».' : 'Si no existe, se creará al ' . ($cx ? 'guardar.' : 'iniciar.')) ?></small>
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

      <div class="field">
        <label for="motivo">Motivo de la intervención</label>
        <textarea id="motivo" name="motivo" rows="2" maxlength="500" <?= $enMarcha ? '' : 'required data-obligatorio' ?> <?= $habitual ? 'autofocus' : '' ?> placeholder="¿Qué pide o qué le pasa al cliente?"><?= e($form['motivo']) ?></textarea>
      </div>

      <?php require __DIR__ . '/../templates/campo_tipo.php'; ?>

      <div class="grid-2">
        <div class="field" data-tipos="facturable bono" <?= in_array($tipoSel, ['', 'facturable', 'bono'], true) ? '' : 'hidden' ?>>
          <label for="coste_hora">Coste por hora <span class="muted">(opcional)</span></label>
          <div class="input-suffix">
            <input id="coste_hora" name="coste_hora" value="<?= e($form['coste_hora']) ?>" inputmode="decimal" placeholder="0,00">
            <span>€/h</span>
          </div>
          <small class="hint" data-importe data-tarifa="<?= TARIFA_BLOQUE_MIN ?>,<?= TARIFA_MINIMO_MIN ?>,<?= TARIFA_CORTESIA_MIN ?>" <?= $enMarcha && $form['coste_hora'] !== '' && $tipoSel === 'facturable' ? '' : 'hidden' ?>>A facturar hasta ahora: <strong data-importe-valor>—</strong></small>
        </div>
        <div class="field field-switch" data-tipos="facturable" <?= in_array($tipoSel, ['', 'facturable'], true) ? '' : 'hidden' ?>>
          <label class="switch">
            <input type="checkbox" name="facturado" value="1" <?= $form['facturado'] ? 'checked' : '' ?>>
            <span></span> Facturado
          </label>
        </div>
      </div>

      <?php if ($enMarcha): ?>
      <div class="field">
        <label for="descripcion">Trabajo efectuado <span class="muted">(se completa al cerrar)</span></label>
        <textarea id="descripcion" name="descripcion" rows="6" placeholder="Puedes ir apuntándolo aquí…"><?= e($form['descripcion']) ?></textarea>
      </div>
      <?php endif; ?>

      <div class="timer-actions">
        <span class="autosave muted" data-autosave-status></span>
        <?php if ($enMarcha): ?>
          <button class="btn btn-ghost" name="accion" value="guardar"><?= icon('save') ?> Guardar</button>
          <button class="btn btn-stop btn-lg" name="accion" value="detener"><?= icon('stop') ?> Detener</button>
        <?php elseif ($cx): ?>
          <button class="btn btn-ghost" form="form-conexion" name="accion" value="descartar_conexion"><?= icon('trash') ?> No fichar</button>
          <button class="btn btn-start btn-lg" name="accion" value="iniciar"><?= icon('check') ?> Confirmar cliente</button>
        <?php else: ?>
          <button class="btn btn-start btn-lg" name="accion" value="iniciar"><?= icon('play') ?> Iniciar</button>
        <?php endif; ?>
      </div>
    </form>
    <?php if ($cx || $cxFichaje['total'] > 0): ?>
      <?php /* Aparte del principal: así Intro en un campo nunca detiene ni descarta */ ?>
      <form method="post" action="fichaje_accion.php" id="form-conexion">
        <?= csrfField() ?>
        <input type="hidden" name="<?= $cx ? 'conexion_id' : 'id' ?>" value="<?= (int) ($cx['id'] ?? $f['id']) ?>">
      </form>
    <?php endif; ?>
  </section>

  <aside class="timer-side">
    <?php if ($pendientes): ?>
    <section class="card">
      <div class="card-head"><h3>AnyDesk sin cliente</h3></div>
      <ul class="active-list">
        <?php foreach ($pendientes as $p): ?>
          <li class="<?= $cx && (int) $p['id'] === (int) $cx['id'] ? 'current' : '' ?>">
            <a href="temporizador.php?conexion=<?= (int) $p['id'] ?>" class="active-info">
              <strong><?= e(direccionAnydesk($p['direccion'])) ?></strong>
              <small class="muted"><?= fecha($p['inicio'], 'd/m H:i') ?>–<?= $p['fin'] ? fecha($p['fin'], 'H:i') : 'ahora' ?></small>
            </a>
            <span class="mini-clock" data-clock <?= $p['fin'] ? '' : 'data-running' ?> data-seconds="<?= (int) $p['segundos'] ?>"><?= hms((int) $p['segundos']) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>

    <?php if ($porCerrar): ?>
    <section class="card">
      <div class="card-head"><h3>Por cerrar</h3><?php if (array_filter(array_column($porCerrar, 'falta'))): ?><a href="clientes_sincronizar.php?volver=temporizador.php" class="btn btn-sm"><?= icon('repeat') ?> Sincronizar</a><?php endif; ?></div>
      <ul class="active-list">
        <?php foreach ($porCerrar as $h): ?>
          <li><a href="fichaje_cierre.php?id=<?= (int) $h['id'] ?>" class="active-info">
            <strong><?= e($h['cliente']) ?></strong>
            <small class="muted"><?= fecha($h['inicio'], 'd/m H:i') ?> · <?= $h['falta'] ? 'falta su ficha en FileMaker' : 'ya se puede cerrar' ?></small>
          </a></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>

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
                <small class="muted"><?= $a['personal'] ? 'Personal · ' : '' ?><?= e($a['proyecto'] ?? 'Sin proyecto') ?></small>
              </a>
              <span class="mini-clock" data-clock data-running data-seconds="<?= (int) $a['segundos'] ?>"><?= hms((int) $a['segundos']) ?></span>
              <?php if ($cx): ?>
              <form method="post" action="fichaje_accion.php">
                <?= csrfField() ?>
                <input type="hidden" name="accion" value="sumar_conexion">
                <input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                <input type="hidden" name="conexion_id" value="<?= (int) $cx['id'] ?>">
                <button class="btn btn-sm" title="Es el mismo trabajo: no crear otro fichaje">Sumar aquí</button>
              </form>
              <?php endif; ?>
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

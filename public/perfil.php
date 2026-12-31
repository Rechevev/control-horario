<?php
require __DIR__ . '/../includes/bootstrap.php';
$usuario = requireLogin();

$errores = [];
$nombre  = $usuario['nombre'];
$tecnico = fmActivo() ? (string) fmTecnico((int) $usuario['id']) : '';

if (isPost()) {
    $accion = input('accion');

    if ($accion === 'datos') {
        $nombre = input('nombre');
        $tecnico = fmActivo() ? mb_strtoupper(input('fm_tecnico')) : '';
        if ($nombre === '' || mb_strlen($nombre) > 100) {
            $errores['nombre'] = 'Indica un nombre (máx. 100 caracteres).';
        }
        if ($err = validarTecnico($tecnico, (int) $usuario['id'])) {
            $errores['fm_tecnico'] = $err;
        }
        if (!$errores) {
            query('UPDATE usuarios SET nombre = :n WHERE id = :id', [':n' => $nombre, ':id' => $usuario['id']]);
            if (fmActivo()) {
                query('UPDATE usuarios SET fm_tecnico = :t WHERE id = :id', [':t' => $tecnico ?: null, ':id' => $usuario['id']]);
            }
            flash('success', 'Datos actualizados.');
            redirect('perfil.php');
        }
    }

    if ($accion === 'password') {
        $actual = (string) ($_POST['actual'] ?? '');
        $nueva  = (string) ($_POST['nueva'] ?? '');
        $rep    = (string) ($_POST['repetir'] ?? '');
        $hash   = query('SELECT password_hash FROM usuarios WHERE id = :id', [':id' => $usuario['id']])->fetchColumn();

        if (!password_verify($actual, (string) $hash)) {
            $errores['actual'] = 'La contraseña actual no es correcta.';
        } elseif ($err = validarPassword($nueva, $rep)) {
            $errores['nueva'] = $err;
        } elseif (password_verify($nueva, (string) $hash)) {
            $errores['nueva'] = 'La nueva contraseña debe ser distinta de la actual.';
        } else {
            query('UPDATE usuarios SET password_hash = :h, debe_cambiar_password = 0 WHERE id = :id',
                [':h' => password_hash($nueva, PASSWORD_DEFAULT), ':id' => $usuario['id']]);
            session_regenerate_id(true);
            flash('success', 'Contraseña cambiada correctamente.');
            redirect('index.php');
        }
    }
}

$pageTitle = 'Mi perfil';
$sinSelector = true;
require __DIR__ . '/../templates/header.php';
?>
<div class="grid-2">
  <section class="card">
    <div class="card-head"><h3>Mis datos</h3></div>
    <form method="post" class="form">
      <?= csrfField() ?>
      <input type="hidden" name="accion" value="datos">
      <div class="field">
        <label for="nombre">Nombre</label>
        <input id="nombre" name="nombre" value="<?= e($nombre) ?>" maxlength="100" required>
        <?php if (isset($errores['nombre'])): ?><small class="error"><?= e($errores['nombre']) ?></small><?php endif; ?>
      </div>
      <?php if (fmActivo()): ?>
      <div class="field">
        <label for="fm_tecnico">Tu id de técnico en FileMaker</label>
        <input id="fm_tecnico" name="fm_tecnico" value="<?= e($tecnico) ?>" maxlength="5" placeholder="Sin indicar" autocomplete="off">
        <small class="hint">Por ejemplo, E4. Tus horas se anotan en FileMaker con él.</small>
        <?php if (isset($errores['fm_tecnico'])): ?><small class="error"><?= e($errores['fm_tecnico']) ?></small><?php endif; ?>
      </div>
      <?php endif; ?>
      <div class="field">
        <label>Email</label>
        <input value="<?= e($usuario['email']) ?>" disabled>
        <small class="hint">Solo un administrador puede cambiar el email.</small>
      </div>
      <div class="field">
        <label>Rol</label>
        <span class="badge <?= $usuario['rol'] === 'admin' ? 'badge-primary' : '' ?>"><?= $usuario['rol'] === 'admin' ? 'Administrador' : 'Usuario' ?></span>
      </div>
      <div class="form-actions"><button class="btn btn-primary">Guardar</button></div>
    </form>
  </section>

  <section class="card">
    <div class="card-head"><h3>Cambiar contraseña</h3></div>
    <?php if ($usuario['debe_cambiar_password']): ?>
      <div class="alert alert-warning">Debes establecer una contraseña nueva para seguir usando la aplicación.</div>
    <?php endif; ?>
    <form method="post" class="form">
      <?= csrfField() ?>
      <input type="hidden" name="accion" value="password">
      <div class="field">
        <label for="actual">Contraseña actual</label>
        <input type="password" id="actual" name="actual" autocomplete="current-password" required>
        <?php if (isset($errores['actual'])): ?><small class="error"><?= e($errores['actual']) ?></small><?php endif; ?>
      </div>
      <div class="field">
        <label for="nueva">Nueva contraseña</label>
        <input type="password" id="nueva" name="nueva" autocomplete="new-password" minlength="<?= PASSWORD_MIN_LEN ?>" required>
        <small class="hint">Mínimo <?= PASSWORD_MIN_LEN ?> caracteres, con letras y números.</small>
        <?php if (isset($errores['nueva'])): ?><small class="error"><?= e($errores['nueva']) ?></small><?php endif; ?>
      </div>
      <div class="field">
        <label for="repetir">Repetir nueva contraseña</label>
        <input type="password" id="repetir" name="repetir" autocomplete="new-password" required>
      </div>
      <div class="form-actions"><button class="btn btn-primary">Cambiar contraseña</button></div>
    </form>
  </section>
</div>
<?php require __DIR__ . '/../templates/footer.php';

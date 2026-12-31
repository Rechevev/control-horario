<?php
require __DIR__ . '/../includes/bootstrap.php';
requireAdmin();

$id     = intParam($_GET, 'id');
$editar = $id !== null;
$u = ['nombre' => '', 'email' => '', 'rol' => 'usuario', 'activo' => 1, 'debe_cambiar_password' => 1, 'fm_tecnico' => ''];

if ($editar) {
    $u = query('SELECT id, nombre, email, rol, fm_tecnico, activo, debe_cambiar_password, bloqueado_hasta FROM usuarios WHERE id = :id', [':id' => $id])->fetch();
    if (!$u) {
        abort(404, 'El usuario no existe.');
    }
}
$esYo    = $editar && $id === currentUserId();
$errores = [];

/** ¿Quedaría al menos un admin activo si este usuario deja de serlo? */
function quedaOtroAdmin(int $excluirId): bool
{
    return (bool) query("SELECT 1 FROM usuarios WHERE rol = 'admin' AND activo = 1 AND id <> :id LIMIT 1", [':id' => $excluirId])->fetchColumn();
}

if (isPost()) {
    $u['nombre'] = input('nombre');
    $u['email']  = mb_strtolower(input('email'));
    $u['rol']    = input('rol') === 'admin' ? 'admin' : 'usuario';
    $u['activo'] = isset($_POST['activo']) ? 1 : 0;
    $u['debe_cambiar_password'] = isset($_POST['debe_cambiar_password']) ? 1 : 0;
    $u['fm_tecnico'] = fmActivo() ? mb_strtoupper(input('fm_tecnico')) : $u['fm_tecnico'];
    $pass = (string) ($_POST['password'] ?? '');
    $rep  = (string) ($_POST['repetir'] ?? '');

    if ($u['nombre'] === '' || mb_strlen($u['nombre']) > 100) {
        $errores['nombre'] = 'Indica un nombre (máx. 100 caracteres).';
    }
    if (!filter_var($u['email'], FILTER_VALIDATE_EMAIL)) {
        $errores['email'] = 'Email no válido.';
    } elseif (query('SELECT 1 FROM usuarios WHERE email = :e AND id <> :id', [':e' => $u['email'], ':id' => $id ?? 0])->fetchColumn()) {
        $errores['email'] = 'Ya existe un usuario con ese email.';
    }
    if (!preg_match('/^(E\d{1,4})?$/', (string) $u['fm_tecnico'])) {
        $errores['fm_tecnico'] = 'Escribe el id tal como está en FileMaker, por ejemplo E4.';
    }
    if (!$editar || $pass !== '') {
        if ($err = validarPassword($pass, $rep)) {
            $errores['password'] = $err;
        }
    }
    // Protecciones para no quedarse sin administradores
    if ($esYo && ($u['rol'] !== 'admin' || !$u['activo'])) {
        $errores['rol'] = 'No puedes quitarte el rol de administrador ni desactivarte a ti mismo.';
    } elseif ($editar && ($u['rol'] !== 'admin' || !$u['activo']) && !quedaOtroAdmin($id)) {
        $errores['rol'] = 'Debe quedar al menos un administrador activo.';
    }

    if (!$errores) {
        $params = [
            ':n' => $u['nombre'], ':e' => $u['email'], ':r' => $u['rol'],
            ':a' => $u['activo'], ':d' => $u['debe_cambiar_password'], ':ft' => $u['fm_tecnico'] ?: null,
        ];
        if ($editar) {
            $sql = 'UPDATE usuarios SET nombre = :n, email = :e, rol = :r, activo = :a, debe_cambiar_password = :d, fm_tecnico = :ft';
            if ($pass !== '') {
                $sql .= ', password_hash = :h, intentos_fallidos = 0, bloqueado_hasta = NULL';
                $params[':h'] = password_hash($pass, PASSWORD_DEFAULT);
            }
            if (isset($_POST['desbloquear'])) {
                $sql .= $pass === '' ? ', intentos_fallidos = 0, bloqueado_hasta = NULL' : '';
            }
            query($sql . ' WHERE id = :id', $params + [':id' => $id]);
            flash('success', 'Usuario actualizado.');
        } else {
            query('INSERT INTO usuarios (nombre, email, rol, activo, debe_cambiar_password, fm_tecnico, password_hash) VALUES (:n, :e, :r, :a, :d, :ft, :h)',
                $params + [':h' => password_hash($pass, PASSWORD_DEFAULT)]);
            flash('success', 'Usuario creado.');
        }
        redirect('usuarios.php');
    }
}

$bloqueado = $editar && !empty($u['bloqueado_hasta']) && strtotime($u['bloqueado_hasta']) > time();
$pageTitle = $editar ? 'Editar usuario' : 'Nuevo usuario';
$sinSelector = true;
require __DIR__ . '/../templates/header.php';
?>
<section class="card narrow">
  <form method="post" class="form">
    <?= csrfField() ?>
    <div class="grid-2">
      <div class="field">
        <label for="nombre">Nombre</label>
        <input id="nombre" name="nombre" value="<?= e($u['nombre']) ?>" maxlength="100" required>
        <?php if (isset($errores['nombre'])): ?><small class="error"><?= e($errores['nombre']) ?></small><?php endif; ?>
      </div>
      <div class="field">
        <label for="email">Email</label>
        <input type="email" id="email" name="email" value="<?= e($u['email']) ?>" maxlength="190" required>
        <?php if (isset($errores['email'])): ?><small class="error"><?= e($errores['email']) ?></small><?php endif; ?>
      </div>
    </div>

    <div class="grid-2">
      <div class="field">
        <label for="rol">Rol</label>
        <select id="rol" name="rol">
          <option value="usuario" <?= $u['rol'] === 'usuario' ? 'selected' : '' ?>>Usuario · ve solo sus datos</option>
          <option value="admin" <?= $u['rol'] === 'admin' ? 'selected' : '' ?>>Administrador · ve todo</option>
        </select>
        <?php if (isset($errores['rol'])): ?><small class="error"><?= e($errores['rol']) ?></small><?php endif; ?>
      </div>
      <div class="field">
        <label>Estado</label>
        <label class="switch"><input type="checkbox" name="activo" <?= $u['activo'] ? 'checked' : '' ?>><span></span> Activo (puede iniciar sesión)</label>
      </div>
    </div>

    <?php if (fmActivo()): ?>
    <div class="field">
      <label for="fm_tecnico">Id de técnico en FileMaker</label>
      <input id="fm_tecnico" name="fm_tecnico" value="<?= e($u['fm_tecnico']) ?>" maxlength="5" placeholder="E4" autocomplete="off">
      <small class="hint">Con él se firman las horas que la aplicación anota en los bonos y tarifas planas.</small>
      <?php if (isset($errores['fm_tecnico'])): ?><small class="error"><?= e($errores['fm_tecnico']) ?></small><?php endif; ?>
    </div>
    <?php endif; ?>

    <fieldset class="fieldset">
      <legend><?= $editar ? 'Restablecer contraseña (opcional)' : 'Contraseña' ?></legend>
      <div class="grid-2">
        <div class="field">
          <label for="password"><?= $editar ? 'Nueva contraseña' : 'Contraseña' ?></label>
          <input type="password" id="password" name="password" autocomplete="new-password" <?= $editar ? '' : 'required' ?>>
          <small class="hint">Mínimo <?= PASSWORD_MIN_LEN ?> caracteres, con letras y números.</small>
          <?php if (isset($errores['password'])): ?><small class="error"><?= e($errores['password']) ?></small><?php endif; ?>
        </div>
        <div class="field">
          <label for="repetir">Repetir contraseña</label>
          <input type="password" id="repetir" name="repetir" autocomplete="new-password">
        </div>
      </div>
      <label class="switch"><input type="checkbox" name="debe_cambiar_password" <?= $u['debe_cambiar_password'] ? 'checked' : '' ?>><span></span> Obligar a cambiarla en el próximo acceso</label>
      <?php if ($bloqueado): ?>
        <label class="switch"><input type="checkbox" name="desbloquear" checked><span></span> Desbloquear (bloqueado por intentos fallidos)</label>
      <?php endif; ?>
    </fieldset>

    <div class="form-actions">
      <a href="usuarios.php" class="btn btn-ghost">Cancelar</a>
      <button class="btn btn-primary"><?= $editar ? 'Guardar cambios' : 'Crear usuario' ?></button>
    </div>
  </form>
</section>
<?php require __DIR__ . '/../templates/footer.php';

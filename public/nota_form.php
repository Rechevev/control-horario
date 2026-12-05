<?php
/**
 * MÓDULO DE EJEMPLO: crear / editar con comprobación de propiedad.
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

$editar = isset($_GET['id']);
// Si ?id= no es suyo (o no existe) => 404. Nunca se carga un registro ajeno.
$nota = $editar
    ? requireOwned('notas', $_GET['id'])
    : ['titulo' => '', 'contenido' => '', 'usuario_id' => ownerIdForWrite()];

$errores = [];

if (isPost()) {
    $nota['titulo']    = input('titulo');
    $nota['contenido'] = input('contenido');
    // Usuario normal: siempre él mismo. Admin: puede asignar propietario.
    $nota['usuario_id'] = ownerIdForWrite(intParam($_POST, 'usuario_id'));

    if ($nota['titulo'] === '' || mb_strlen($nota['titulo']) > 150) {
        $errores['titulo'] = 'Indica un título (máx. 150 caracteres).';
    }

    if (!$errores) {
        if ($editar) {
            [$guard, $gp] = writeGuard();   // defensa extra: AND usuario_id = yo
            query(
                "UPDATE notas SET titulo = :t, contenido = :c, usuario_id = :u WHERE id = :id $guard",
                [':t' => $nota['titulo'], ':c' => $nota['contenido'] ?: null, ':u' => $nota['usuario_id'], ':id' => $nota['id']] + $gp
            );
            flash('success', 'Nota actualizada.');
        } else {
            query(
                'INSERT INTO notas (usuario_id, titulo, contenido) VALUES (:u, :t, :c)',
                [':u' => $nota['usuario_id'], ':t' => $nota['titulo'], ':c' => $nota['contenido'] ?: null]
            );
            flash('success', 'Nota creada.');
        }
        redirect('notas.php');
    }
}

$pageTitle = $editar ? 'Editar nota' : 'Nueva nota';
require __DIR__ . '/../templates/header.php';
?>
<section class="card narrow">
  <form method="post" class="form">
    <?= csrfField() ?>

    <?php if (isAdmin()): ?>
      <div class="field">
        <label for="usuario_id">Propietario</label>
        <select id="usuario_id" name="usuario_id">
          <?php foreach (userOptions(false) as $uid => $nombre): ?>
            <option value="<?= (int) $uid ?>" <?= (int) $nota['usuario_id'] === (int) $uid ? 'selected' : '' ?>><?= e($nombre) ?></option>
          <?php endforeach; ?>
        </select>
        <small class="hint">Solo los administradores pueden asignar el propietario.</small>
      </div>
    <?php endif; ?>

    <div class="field">
      <label for="titulo">Título</label>
      <input id="titulo" name="titulo" value="<?= e($nota['titulo']) ?>" maxlength="150" required autofocus>
      <?php if (isset($errores['titulo'])): ?><small class="error"><?= e($errores['titulo']) ?></small><?php endif; ?>
    </div>
    <div class="field">
      <label for="contenido">Contenido</label>
      <textarea id="contenido" name="contenido" rows="6"><?= e($nota['contenido']) ?></textarea>
    </div>

    <div class="form-actions">
      <a href="notas.php" class="btn btn-ghost">Cancelar</a>
      <button class="btn btn-primary"><?= $editar ? 'Guardar cambios' : 'Crear nota' ?></button>
    </div>
  </form>
</section>
<?php require __DIR__ . '/../templates/footer.php';

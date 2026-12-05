<?php
require __DIR__ . '/../includes/bootstrap.php';

if (isLoggedIn()) {
    redirect('index.php');
}

$email = '';
$error = null;

if (isPost()) {
    $email = mb_strtolower(input('email'));
    $pass  = (string) ($_POST['password'] ?? '');

    if ($email === '' || $pass === '') {
        $error = 'Introduce email y contraseña.';
    } else {
        $error = attemptLogin($email, $pass);
        if ($error === null) {
            $destino = $_SESSION['volver_a'] ?? 'index.php';
            unset($_SESSION['volver_a']);
            // Solo redirecciones internas (evita open redirect)
            if (!is_string($destino) || !str_starts_with($destino, '/') || str_starts_with($destino, '//')) {
                $destino = 'index.php';
            }
            redirect($destino);
        }
    }
}

$pageTitle = 'Iniciar sesión';
require __DIR__ . '/../templates/header.php';
?>
<div class="auth-card">
  <div class="auth-head">
    <span class="brand-logo lg"><?= e(iniciales(APP_NAME)) ?></span>
    <h1><?= e(APP_NAME) ?></h1>
    <p>Accede con tu cuenta para continuar</p>
  </div>

  <?php foreach (takeFlashes() as [$tipo, $msg]): ?>
    <div class="alert alert-<?= e($tipo) ?>"><?= e($msg) ?></div>
  <?php endforeach; ?>
  <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

  <form method="post" class="form" novalidate>
    <?= csrfField() ?>
    <div class="field">
      <label for="email">Email</label>
      <input type="email" id="email" name="email" value="<?= e($email) ?>" autocomplete="username" required autofocus>
    </div>
    <div class="field">
      <label for="password">Contraseña</label>
      <input type="password" id="password" name="password" autocomplete="current-password" required>
    </div>
    <button class="btn btn-primary btn-block"><?= icon('lock') ?> Entrar</button>
  </form>
</div>
<?php require __DIR__ . '/../templates/footer.php';

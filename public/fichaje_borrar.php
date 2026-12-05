<?php
/** Borrado de un fichaje. Solo POST + CSRF + propiedad. */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

if (!isPost()) {
    redirect('fichajes.php');
}
$f = requireOwned('fichajes', $_POST['id'] ?? null);   // 404 si no es suyo
deleteOwned('fichajes', (int) $f['id']);
flash('success', 'Fichaje eliminado.');

$volver = input('volver');
redirect(preg_match('/^[a-z_]+\.php(\?[^\s]*)?$/', $volver) ? $volver : 'fichajes.php');

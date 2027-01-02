<?php
/** Borrado de un fichaje. Solo POST + CSRF + propiedad. */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

if (!isPost()) {
    redirect('fichajes.php');
}
$f = requireOwned('fichajes', $_POST['id'] ?? null);   // 404 si no es suyo
if (fichajeAnotado((int) $f['id'])) {
    flash('warning', AVISO_ANOTADO);
    redirect(destinoVolver(input('volver'), 'fichajes.php'));
}
deleteOwned('fichajes', (int) $f['id']);
flash('success', 'Fichaje eliminado.');

redirect(destinoVolver(input('volver'), 'fichajes.php'));

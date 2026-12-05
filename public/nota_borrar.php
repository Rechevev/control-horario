<?php
/**
 * MÓDULO DE EJEMPLO: borrado seguro. Solo POST + CSRF + propiedad.
 */
require __DIR__ . '/../includes/bootstrap.php';
requireLogin();

if (!isPost()) {
    redirect('notas.php');
}
$nota = requireOwned('notas', $_POST['id'] ?? null);   // 404 si no es suya
deleteOwned('notas', (int) $nota['id']);
flash('success', 'Nota eliminada.');
redirect('notas.php');

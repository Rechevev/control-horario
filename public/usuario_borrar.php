<?php
require __DIR__ . '/../includes/bootstrap.php';
requireAdmin();

if (!isPost()) {
    redirect('usuarios.php');
}
$id = intParam($_POST, 'id');

if (!$id || !userExists($id)) {
    flash('danger', 'El usuario no existe.');
} elseif ($id === currentUserId()) {
    flash('danger', 'No puedes eliminar tu propio usuario.');
} else {
    try {
        query('DELETE FROM usuarios WHERE id = :id', [':id' => $id]);
        flash('success', 'Usuario eliminado.');
    } catch (PDOException $ex) {
        if ($ex->getCode() === '23000') {   // tiene datos asociados (FK RESTRICT)
            flash('warning', 'Este usuario tiene datos asociados. Desactívalo en lugar de eliminarlo para conservar el histórico.');
        } else {
            throw $ex;
        }
    }
}
redirect('usuarios.php');

<?php
require __DIR__ . '/../includes/bootstrap.php';

// Solo por POST (con CSRF, validado en bootstrap) para que un enlace externo no cierre tu sesión
if (isPost()) {
    logoutUser();
    flash('success', 'Has cerrado sesión.');
}
redirect('login.php');

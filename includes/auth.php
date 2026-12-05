<?php
declare(strict_types=1);

/**
 * Usuario autenticado, releído de la BD en cada petición (una sola vez).
 * Así, si el admin desactiva a alguien o le cambia el rol, surte efecto al instante.
 */
function currentUser(): ?array
{
    static $cargado = false, $usuario = null;
    if ($cargado) {
        return $usuario;
    }
    $cargado = true;

    $id = $_SESSION['usuario_id'] ?? null;
    if (!$id) {
        return null;
    }
    $usuario = query(
        'SELECT id, nombre, email, rol, activo, debe_cambiar_password FROM usuarios WHERE id = :id',
        [':id' => $id]
    )->fetch() ?: null;

    if (!$usuario || !$usuario['activo']) {
        $usuario = null;
        logoutUser();
    }
    return $usuario;
}

function currentUserId(): ?int
{
    $u = currentUser();
    return $u ? (int) $u['id'] : null;
}

function isLoggedIn(): bool
{
    return currentUser() !== null;
}

function isAdmin(): bool
{
    return (currentUser()['rol'] ?? null) === 'admin';
}

/**
 * Intenta iniciar sesión. Devuelve null si todo va bien o un mensaje de error.
 */
function attemptLogin(string $email, string $password): ?string
{
    $u = query(
        'SELECT id, password_hash, activo, intentos_fallidos, bloqueado_hasta FROM usuarios WHERE email = :email',
        [':email' => $email]
    )->fetch();

    $error = 'Email o contraseña incorrectos.';

    if (!$u) {
        // Mismo coste de tiempo que con un usuario real (evita enumerar emails)
        password_verify($password, '$2y$10$bWYp3pT.01Z4TiQI8k8EJuk/H8X5wdcBC77w5B1qDZAT/5y/iDY8y');
        return $error;
    }
    if ($u['bloqueado_hasta'] && strtotime($u['bloqueado_hasta']) > time()) {
        $min = (int) ceil((strtotime($u['bloqueado_hasta']) - time()) / 60);
        return "Cuenta bloqueada temporalmente por intentos fallidos. Prueba en {$min} min.";
    }
    if (!password_verify($password, $u['password_hash'])) {
        $intentos = $u['intentos_fallidos'] + 1;
        $bloqueo  = $intentos >= LOGIN_MAX_INTENTOS
            ? date('Y-m-d H:i:s', time() + LOGIN_BLOQUEO_MIN * 60)
            : null;
        query(
            'UPDATE usuarios SET intentos_fallidos = :i, bloqueado_hasta = :b WHERE id = :id',
            [':i' => $bloqueo ? 0 : $intentos, ':b' => $bloqueo, ':id' => $u['id']]
        );
        return $error;
    }
    if (!$u['activo']) {
        return 'Tu usuario está desactivado. Contacta con el administrador.';
    }

    // Rehash si PHP cambia el algoritmo por defecto
    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        query('UPDATE usuarios SET password_hash = :h WHERE id = :id',
            [':h' => password_hash($password, PASSWORD_DEFAULT), ':id' => $u['id']]);
    }
    query('UPDATE usuarios SET intentos_fallidos = 0, bloqueado_hasta = NULL, ultimo_acceso = NOW() WHERE id = :id',
        [':id' => $u['id']]);

    session_regenerate_id(true);          // evita fijación de sesión
    $_SESSION['usuario_id'] = (int) $u['id'];
    unset($_SESSION['ver_datos_de']);
    return null;
}

function logoutUser(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    session_start();
}

/** Exige sesión iniciada. Si debe cambiar la contraseña, le lleva al perfil. */
function requireLogin(): array
{
    $u = currentUser();
    if (!$u) {
        $_SESSION['volver_a'] = $_SERVER['REQUEST_URI'] ?? null;
        redirect('login.php');
    }
    if ($u['debe_cambiar_password'] && currentPage() !== 'perfil.php') {
        flash('warning', 'Por seguridad, cambia tu contraseña antes de continuar.');
        redirect('perfil.php');
    }
    return $u;
}

/** Exige rol administrador. Úsalo en TODAS las páginas de administración. */
function requireAdmin(): array
{
    $u = requireLogin();
    if ($u['rol'] !== 'admin') {
        abort(403, 'Esta sección es solo para administradores.');
    }
    return $u;
}

function validarPassword(string $pass, string $repetir): ?string
{
    if (mb_strlen($pass) < PASSWORD_MIN_LEN) {
        return 'La contraseña debe tener al menos ' . PASSWORD_MIN_LEN . ' caracteres.';
    }
    if (!preg_match('/[A-Za-z]/', $pass) || !preg_match('/\d/', $pass)) {
        return 'La contraseña debe combinar letras y números.';
    }
    if ($pass !== $repetir) {
        return 'Las contraseñas no coinciden.';
    }
    return null;
}

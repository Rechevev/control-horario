<?php
/**
 * Crea (o restablece) un administrador desde la terminal.
 *   php scripts/crear_admin.php "Nombre Apellido" correo@dominio.com
 * Pide la contraseña sin mostrarla.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Solo desde la terminal.\n");
}
if (!is_file(__DIR__ . '/../config/config.php')) {
    http_response_code(500);
    exit('Falta config/config.php. Copia config/config.example.php como config/config.php y ajusta los datos de conexión.' . PHP_EOL);
}
require __DIR__ . '/../config/config.php';
require __DIR__ . '/../includes/db.php';

[$_, $nombre, $email] = array_pad($argv, 3, null);
if (!$nombre || !$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    exit("Uso: php scripts/crear_admin.php \"Nombre\" email@dominio.com\n");
}

echo 'Contraseña: ';
if (DIRECTORY_SEPARATOR === '/') { system('stty -echo'); }
$pass = trim((string) fgets(STDIN));
if (DIRECTORY_SEPARATOR === '/') { system('stty echo'); }
echo "\n";
if (strlen($pass) < PASSWORD_MIN_LEN) {
    exit('La contraseña debe tener al menos ' . PASSWORD_MIN_LEN . " caracteres.\n");
}

query(
    "INSERT INTO usuarios (nombre, email, password_hash, rol, activo, debe_cambiar_password)
     VALUES (:n, :e, :h, 'admin', 1, 0)
     ON DUPLICATE KEY UPDATE nombre = VALUES(nombre), password_hash = VALUES(password_hash),
                             rol = 'admin', activo = 1, intentos_fallidos = 0, bloqueado_hasta = NULL",
    [':n' => $nombre, ':e' => mb_strtolower($email), ':h' => password_hash($pass, PASSWORD_DEFAULT)]
);
echo "Administrador listo: $email\n";

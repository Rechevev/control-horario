<?php
declare(strict_types=1);

/** Conexión PDO única por petición. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', DB_HOST, DB_PORT, DB_NAME);
    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,   // consultas preparadas reales
        ]);
        // Misma zona horaria en MySQL que en PHP (APP_TZ): CURRENT_TIMESTAMP, CURDATE()…
        $pdo->exec("SET time_zone = '" . date('P') . "'");
    } catch (PDOException $ex) {
        error_log('Error de conexión BD: ' . $ex->getMessage());
        http_response_code(500);
        exit(APP_ENV === 'local'
            ? 'No se pudo conectar a la base de datos: ' . htmlspecialchars($ex->getMessage())
            : 'Error de conexión con la base de datos.');
    }
    return $pdo;
}

/** Atajo: prepara, ejecuta y devuelve el statement. */
function query(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

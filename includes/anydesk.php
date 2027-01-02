<?php
declare(strict_types=1);

/**
 * =============================================================================
 *  CONEXIONES DE ANYDESK
 * =============================================================================
 *  scripts/anydesk/vigilar.php detecta en el Mac las conexiones que inicia el
 *  usuario y las guarda en conexiones_anydesk. Aquí se les pone cliente.
 *  Son personales: siempre se filtran por el usuario de la sesión, también si es
 *  admin, así que no pasan por "Ver datos de" ni necesitan estar en OWNED_TABLES.
 * =============================================================================
 */

/** ¿Está instalada la integración? (la app funciona igual sin la migración 002) */
function anydeskInstalado(): bool
{
    static $si = null;
    return $si ??= (bool) query("SHOW TABLES LIKE 'conexiones\\_anydesk'")->fetchColumn();
}

/** Conexión del usuario actual, o null si no existe o no es suya. */
function conexionPropia(?int $id): ?array
{
    if (!$id || !anydeskInstalado()) {
        return null;
    }
    return query(
        'SELECT * FROM conexiones_anydesk WHERE id = :id AND usuario_id = :u',
        [':id' => $id, ':u' => currentUserId()]
    )->fetch() ?: null;
}

/** Conexiones que esperan cliente (las más recientes primero). */
function conexionesPendientes(int $usuarioId): array
{
    if (!anydeskInstalado()) {
        return [];
    }
    return query(
        'SELECT x.*, TIMESTAMPDIFF(SECOND, x.inicio, COALESCE(x.fin, :ahora)) AS segundos
           FROM conexiones_anydesk x
          WHERE x.usuario_id = :u AND x.fichaje_id IS NULL AND x.descartada = 0
          ORDER BY x.inicio DESC LIMIT 20',
        [':ahora' => ahora(), ':u' => $usuarioId]
    )->fetchAll();
}

/** Cliente al que se fichó la última conexión con ese mismo equipo. */
function clienteHabitual(string $direccion, int $usuarioId): ?array
{
    return query(
        'SELECT c.id, c.nombre, c.personal_de
           FROM conexiones_anydesk x
           JOIN fichajes f ON f.id = x.fichaje_id
           JOIN clientes c ON c.id = f.cliente_id
          WHERE x.usuario_id = :u AND x.direccion = :d AND c.activo = 1 AND ' . sqlClienteVisible('c') . '
          ORDER BY x.inicio DESC LIMIT 1',
        [':u' => $usuarioId, ':d' => $direccion]
    )->fetch() ?: null;
}

/** Resumen de las conexiones de un fichaje: ['total', 'fin']; fin = null si alguna sigue abierta. */
function conexionesDeFichaje(int $fichajeId): array
{
    if (!anydeskInstalado()) {
        return ['total' => 0, 'fin' => null];
    }
    $r = query(
        'SELECT COUNT(*) AS total, COALESCE(SUM(fin IS NULL), 0) AS abiertas, MAX(fin) AS fin
           FROM conexiones_anydesk WHERE fichaje_id = :f',
        [':f' => $fichajeId]
    )->fetch();
    return ['total' => (int) $r['total'], 'fin' => (int) $r['abiertas'] === 0 ? $r['fin'] : null];
}

/** 1963850338 => "1 963 850 338", como lo muestra AnyDesk. Los alias no cambian. */
function direccionAnydesk(string $d): string
{
    return ctype_digit($d) ? number_format((int) $d, 0, '', ' ') : $d;
}

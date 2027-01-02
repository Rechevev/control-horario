<?php
declare(strict_types=1);

/**
 * =============================================================================
 *  CONTROL DE PROPIEDAD DE LOS DATOS
 * =============================================================================
 *  Regla: todos los datos tienen propietario (usuario_id). Un usuario solo ve y
 *  modifica lo suyo; el administrador, todo. Se valida en el SERVIDOR en cada
 *  operación: ocultar botones no es seguridad.
 *
 *  Uso típico en un listado:
 *      [$where, $params] = ownerScope('n');
 *      $filas = query("SELECT n.* FROM notas n WHERE $where ORDER BY n.id DESC", $params)->fetchAll();
 *
 *  Uso típico al editar / borrar (?id=25 manipulado => 404):
 *      $nota = requireOwned('notas', $_GET['id'] ?? null);
 *      [$guard, $gp] = writeGuard();
 *      query("UPDATE notas SET titulo = :t WHERE id = :id $guard", [':t' => $t, ':id' => $nota['id']] + $gp);
 *
 *  Al crear:
 *      $propietario = ownerIdForWrite(intParam($_POST, 'usuario_id'));
 * =============================================================================
 */

/** Tablas con columna "personal": esas filas solo las ve su dueño, tampoco el admin. */
const TABLAS_CON_PERSONAL = ['fichajes'];

/**
 * Usuario cuyos datos se están viendo.
 *  - Usuario normal: siempre él mismo (no se puede cambiar).
 *  - Admin: el elegido en "Ver datos de", o null = todos.
 */
function viewingUserId(): ?int
{
    if (!isAdmin()) {
        return currentUserId();
    }
    $v = $_SESSION['ver_datos_de'] ?? null;
    return $v ? (int) $v : null;
}

/** Procesa ?ver=ID|todos (solo admin). Se llama desde bootstrap. */
function handleOwnerSelector(): void
{
    if (!array_key_exists('ver', $_GET) || !isAdmin()) {
        return;
    }
    $ver = $_GET['ver'];
    if ($ver === 'todos' || $ver === '') {
        unset($_SESSION['ver_datos_de']);
    } elseif (($id = filter_var($ver, FILTER_VALIDATE_INT)) && userExists($id)) {
        $_SESSION['ver_datos_de'] = $id;
    }
    redirect(urlWith(['ver' => null, 'pagina' => null]));
}

/**
 * Condición WHERE para filtrar por propietario en listados y totales.
 * Devuelve [string $sql, array $params]. Nunca devuelve una cadena vacía,
 * para poder escribir siempre "WHERE $where".
 */
function ownerScope(string $alias = '', string $tabla = 'fichajes'): array
{
    if ($alias !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
        throw new InvalidArgumentException('Alias no válido');
    }
    $p = $alias !== '' ? "$alias." : '';
    $col = $p . 'usuario_id';
    $uid = viewingUserId();
    $hayPersonal = in_array($tabla, TABLAS_CON_PERSONAL, true);

    if ($uid === null) {               // admin viendo "Todos"
        return $hayPersonal ? ["({$p}personal = 0 OR $col = :owner_id)", [':owner_id' => currentUserId()]] : ['1=1', []];
    }
    return ["$col = :owner_id" . ($hayPersonal && $uid !== currentUserId() ? " AND {$p}personal = 0" : ''), [':owner_id' => $uid]];
}

/**
 * Condición extra para UPDATE / DELETE (defensa en profundidad).
 * Para un usuario normal añade "AND usuario_id = :guard_uid"; el admin solo queda fuera de lo personal de los demás.
 */
function writeGuard(string $alias = '', string $tabla = 'fichajes'): array
{
    $p = $alias !== '' ? "$alias." : '';
    $col = $p . 'usuario_id';
    if (isAdmin()) {
        return in_array($tabla, TABLAS_CON_PERSONAL, true) ? ["AND ({$p}personal = 0 OR $col = :guard_uid)", [':guard_uid' => currentUserId()]] : ['', []];
    }
    return ["AND $col = :guard_uid", [':guard_uid' => currentUserId()]];
}

function assertOwnedTable(string $tabla): void
{
    if (!in_array($tabla, OWNED_TABLES, true)) {
        throw new InvalidArgumentException("La tabla '$tabla' no está en OWNED_TABLES");
    }
}

/** Devuelve el registro si existe y el usuario tiene derecho sobre él; si no, null. */
function findOwned(string $tabla, int $id): ?array
{
    assertOwnedTable($tabla);
    [$guard, $gp] = writeGuard(tabla: $tabla);
    $fila = query("SELECT * FROM `$tabla` WHERE id = :id $guard LIMIT 1", [':id' => $id] + $gp)->fetch();
    return $fila ?: null;
}

/**
 * Igual que findOwned() pero corta con 404 si no es suyo.
 * Se responde 404 (no 403) para no revelar que el registro existe.
 */
function requireOwned(string $tabla, mixed $id): array
{
    $id  = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $fila = $id ? findOwned($tabla, $id) : null;
    if (!$fila) {
        error_log(sprintf('[propiedad] usuario %s intentó acceder a %s#%s', currentUserId() ?? '-', $tabla, var_export($id, true)));
        abort(404, 'El registro no existe o no tienes permiso para verlo.');
    }
    return $fila;
}

/** Borra un registro respetando la propiedad. Devuelve true si se borró. */
function deleteOwned(string $tabla, int $id): bool
{
    assertOwnedTable($tabla);
    [$guard, $gp] = writeGuard(tabla: $tabla);
    return query("DELETE FROM `$tabla` WHERE id = :id $guard", [':id' => $id] + $gp)->rowCount() > 0;
}

/**
 * Propietario que se grabará al crear o reasignar un registro.
 *  - Usuario normal: SIEMPRE él mismo, aunque manipule el formulario.
 *  - Admin: el usuario indicado (si existe), si no el de "Ver datos de", si no él.
 */
function ownerIdForWrite(?int $solicitado = null): int
{
    if (!isAdmin()) {
        return currentUserId();
    }
    if ($solicitado && userExists($solicitado)) {
        return $solicitado;
    }
    return viewingUserId() ?? currentUserId();
}

function userExists(int $id): bool
{
    return (bool) query('SELECT 1 FROM usuarios WHERE id = :id', [':id' => $id])->fetchColumn();
}

/** Lista id => nombre de usuarios (para desplegables del admin). */
function userOptions(bool $soloActivos = true): array
{
    $sql = 'SELECT id, nombre FROM usuarios' . ($soloActivos ? ' WHERE activo = 1' : '') . ' ORDER BY nombre';
    return query($sql)->fetchAll(PDO::FETCH_KEY_PAIR);
}

/** Desplegable "Ver datos de" (solo se pinta para el admin). */
function ownerSelector(): string
{
    if (!isAdmin()) {
        return '';
    }
    $actual = viewingUserId();
    $html  = '<form method="get" class="owner-selector" action="' . e(currentPage()) . '">';
    foreach ($_GET as $k => $v) {
        if ($k !== 'ver' && $k !== 'pagina' && is_string($v)) {
            $html .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
        }
    }
    $html .= '<label for="ver">' . icon('eye') . '<span>Ver datos de</span></label>';
    $html .= '<select name="ver" id="ver" data-autosubmit>';
    $html .= '<option value="todos"' . ($actual === null ? ' selected' : '') . '>Todos</option>';
    foreach (userOptions(false) as $id => $nombre) {
        $sel = $actual === (int) $id ? ' selected' : '';
        $html .= '<option value="' . (int) $id . '"' . $sel . '>' . e($nombre) . '</option>';
    }
    $html .= '</select><noscript><button class="btn btn-sm">Ver</button></noscript></form>';
    return $html;
}

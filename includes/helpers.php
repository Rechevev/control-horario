<?php
declare(strict_types=1);

/** Escapa texto para HTML. Úsalo SIEMPRE al imprimir datos. */
function e(mixed $valor): string
{
    return htmlspecialchars((string) ($valor ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function isPost(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/** Texto de $_POST recortado. */
function input(string $clave, string $porDefecto = ''): string
{
    $v = $_POST[$clave] ?? $porDefecto;
    return is_string($v) ? trim($v) : $porDefecto;
}

/** Página local indicada en "volver" (nunca una URL externa) o la de por defecto. */
function destinoVolver(mixed $v, string $porDefecto): string
{
    return is_string($v) && preg_match('/^[a-z_]+\.php(\?[^\s]*)?$/D', $v) ? $v : $porDefecto;
}

/** Entero positivo de un array ($_GET/$_POST) o null. */
function intParam(array $origen, string $clave): ?int
{
    $v = filter_var($origen[$clave] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $v === false ? null : $v;
}

// --- Mensajes flash ------------------------------------------------------------
function flash(string $tipo, string $mensaje): void
{
    $_SESSION['flash'][] = [$tipo, $mensaje];
}

function takeFlashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

// --- Formato -------------------------------------------------------------------
function fecha(?string $dt, string $formato = 'd/m/Y H:i'): string
{
    if (!$dt) {
        return '—';
    }
    return (new DateTime($dt))->format($formato);
}

function iniciales(string $nombre): string
{
    $partes = preg_split('/\s+/', trim($nombre)) ?: [];
    $ini = '';
    foreach (array_slice($partes, 0, 2) as $p) {
        $ini .= mb_strtoupper(mb_substr($p, 0, 1));
    }
    return $ini ?: '?';
}

// --- Navegación ----------------------------------------------------------------
function currentPage(): string
{
    return basename($_SERVER['SCRIPT_NAME'] ?? '');
}

/** Devuelve 'active' si la página actual está en la lista. */
function navActive(string ...$paginas): string
{
    return in_array(currentPage(), $paginas, true) ? 'active' : '';
}

/** URL actual con parámetros GET modificados (null elimina el parámetro). */
function urlWith(array $cambios): string
{
    $q = array_merge($_GET, $cambios);
    $q = array_filter($q, fn ($v) => $v !== null && $v !== '');
    return currentPage() . ($q ? '?' . http_build_query($q) : '');
}

/** Muestra una página de error con el layout y termina. */
function abort(int $codigo, string $mensaje = ''): never
{
    http_response_code($codigo);
    $titulos = [403 => 'Acceso denegado', 404 => 'No encontrado', 419 => 'Sesión caducada', 500 => 'Error interno'];
    $pageTitle = $titulos[$codigo] ?? 'Error';
    $errorCode = $codigo;
    $errorMsg  = $mensaje;
    require __DIR__ . '/../templates/error.php';
    exit;
}

function icon(string $nombre): string
{
    static $iconos = [
        'home'   => '<path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>',
        'note'   => '<path d="M6 3h9l5 5v13H6z"/><path d="M14 3v6h6M9 13h7M9 17h5"/>',
        'users'  => '<circle cx="9" cy="8" r="4"/><path d="M2 21c0-4 3-6 7-6s7 2 7 6"/><path d="M16 4a4 4 0 0 1 0 8M22 21c0-3-2-5-4-5.5"/>',
        'user'   => '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 4-6 8-6s8 2 8 6"/>',
        'logout' => '<path d="M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4M10 17l-5-5 5-5M5 12h11"/>',
        'plus'   => '<path d="M12 5v14M5 12h14"/>',
        'edit'   => '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13.5 6.5 4 4"/>',
        'trash'  => '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>',
        'menu'   => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'eye'    => '<path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'shield' => '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6z"/><path d="m9 12 2 2 4-4"/>',
        'clock'  => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'play'   => '<path d="M7 4.5v15l12-7.5z" fill="currentColor"/>',
        'stop'   => '<rect x="6" y="6" width="12" height="12" rx="2" fill="currentColor"/>',
        'building' => '<path d="M4 21V5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v16M15 9h4a1 1 0 0 1 1 1v11M2 21h20M8 8h3M8 12h3M8 16h3"/>',
        'folder' => '<path d="M3 6a1 1 0 0 1 1-1h5l2 2h9a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z"/>',
        'upload' => '<path d="M12 16V4M7 9l5-5 5 5M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
        'download' => '<path d="M12 4v12M7 11l5 5 5-5M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/>',
        'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'check'  => '<path d="m5 12 5 5 9-10"/>',
        'list'   => '<path d="M9 6h11M9 12h11M9 18h11M4 6h.01M4 12h.01M4 18h.01"/>',
        'euro'   => '<path d="M17 6.5A7 7 0 1 0 17 17.5M4 10h9M4 14h9"/>',
        'repeat' => '<path d="M17 2l3 3-3 3M4 11V9a4 4 0 0 1 4-4h12M7 22l-3-3 3-3M20 13v2a4 4 0 0 1-4 4H4"/>',
        'save'   => '<path d="M5 3h11l5 5v12a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z"/><path d="M7 3v6h9M7 21v-7h10v7"/>',
        'ticket' => '<path d="M3 8a1 1 0 0 1 1-1h16a1 1 0 0 1 1 1v2a2 2 0 0 0 0 4v2a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-2a2 2 0 0 0 0-4z"/><path d="M14 7v10" stroke-dasharray="2 2.5"/>',
        'file'   => '<path d="M6 3h8l5 5v12a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z"/><path d="M14 3v5h5M9 13h6M9 17h6"/>',
        'print'  => '<path d="M7 8V3h10v5M7 17H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1h16a1 1 0 0 1 1 1v7a1 1 0 0 1-1 1h-3"/><path d="M7 14h10v7H7z"/>',
        'lock'   => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
    ];
    $p = $iconos[$nombre] ?? '';
    return '<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

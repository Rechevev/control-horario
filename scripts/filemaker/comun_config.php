<?php
declare(strict_types=1);

/** Funciones que comparten modo_pruebas.php y escritura_real.php para cambiar config/config.php. */

/** Cambia cada constante donde esté en el texto de la configuración; si falta, la añade detrás de declare(). */
function ponerConstantes(string $txt, array $constantes): string
{
    $nuevas = '';
    foreach ($constantes as $nombre => $valor) {
        $valor = var_export($valor, true);
        $txt = preg_replace_callback('/^([ \t]*const[ \t]+' . $nombre . '[ \t]*=[ \t]*)[^;\n]*;/m', fn ($m) => $m[1] . $valor . ';', $txt, 1, $n);
        $nuevas .= $n ? '' : "\nconst $nombre = $valor;";
    }
    if ($nuevas !== '') {
        $tras = preg_match('/declare\(strict_types\s*=\s*1\);/', $txt, $m) ? $m[0] : '<' . '?php';
        $txt = substr_replace($txt, $tras . $nuevas, strpos($txt, $tras), strlen($tras));
    }
    return $txt;
}

/** ¿La configuración guardada en $archivo se puede cargar y tiene esos valores? */
function configCumple(string $archivo, array $constantes): bool
{
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require $argv[1]; foreach (json_decode($argv[2], true) as $k => $v) { if (!defined($k) || constant($k) !== $v) { exit(1); } }')
        . ' ' . escapeshellarg($archivo) . ' ' . escapeshellarg((string) json_encode($constantes)) . ' 2>/dev/null', $salida, $codigo);
    return $codigo === 0;
}

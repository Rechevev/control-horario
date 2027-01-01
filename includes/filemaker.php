<?php
declare(strict_types=1);

/**
 * Conexión con FileMaker Server por su Data API (REST).
 * Se configura en config.php con FM_SERVIDOR, FM_BASE, FM_USUARIO y FM_CLAVE.
 * Cada archivo de FileMaker es una conexión aparte: FM_BASE es el de por defecto y
 * desdeConfig('Otro archivo') abre otro con la misma cuenta, que debe existir en él.
 * La cuenta de FileMaker necesita el privilegio extendido fmrest.
 * FM_IP (opcional) fija la IP interna del servidor sin tocar /etc/hosts. El certificado
 * se comprueba siempre contra el nombre de FM_SERVIDOR.
 */
final class FileMakerError extends RuntimeException
{
}

final class FileMaker
{
    private string $url;
    private string $base;
    private ?string $token = null;

    public function __construct(string $servidor, string $base, private string $usuario, private string $clave, private string $ip = '')
    {
        // La clave viaja en cada inicio de sesión: solo por HTTPS (http, únicamente en este mismo equipo)
        if (!preg_match('~^(https://|http://(localhost|127\.0\.0\.1)(:\d+)?(/|$))~i', $servidor)) {
            throw new FileMakerError('FM_SERVIDOR debe empezar por https://');
        }
        $this->url = rtrim($servidor, '/') . '/fmi/data/vLatest/databases';
        $this->base = '/' . rawurlencode($base);
    }

    /** ¿Está rellena la configuración? */
    public static function configurado(): bool
    {
        return defined('FM_SERVIDOR') && FM_SERVIDOR !== '' && defined('FM_BASE') && defined('FM_USUARIO') && defined('FM_CLAVE');
    }

    public static function desdeConfig(string $archivo = FM_BASE): self
    {
        return new self(FM_SERVIDOR, $archivo, FM_USUARIO, FM_CLAVE, defined('FM_IP') ? FM_IP : '');
    }

    /** Archivos del servidor accesibles por la Data API (sin abrir sesión en ninguno). */
    public function archivos(): array
    {
        $r = $this->enviar('GET', '', [$this->basica()]);
        return array_column($r['databases'] ?? [], 'name');
    }

    /** Nombres de todas las presentaciones que ve la cuenta, también dentro de carpetas. */
    public function presentaciones(): array
    {
        $nombres = [];
        $recorrer = function (array $lista) use (&$recorrer, &$nombres): void {
            foreach ($lista as $p) {
                if (!empty($p['isFolder'])) {
                    $recorrer($p['folderLayoutNames'] ?? []);
                } elseif (($p['name'] ?? '') !== '' && $p['name'] !== '-') {
                    $nombres[] = $p['name'];
                }
            }
        };
        $recorrer($this->pedir('GET', '/layouts')['layouts'] ?? []);
        return $nombres;
    }

    /** Campos de una presentación: ['campos' => [...], 'portales' => [nombre => [...]], 'listas' => [...]] */
    public function campos(string $presentacion): array
    {
        $r = $this->pedir('GET', '/layouts/' . rawurlencode($presentacion));
        return ['campos' => $r['fieldMetaData'] ?? [], 'portales' => $r['portalMetaData'] ?? [], 'listas' => $r['valueLists'] ?? []];
    }

    /**
     * Registros que cumplen el criterio (campo => valor, con los operadores de FileMaker).
     * Hasta 500, sin portales; con $ultimos, los de valor más alto en ese campo. Mismo formato que registros(). Solo lectura.
     */
    public function buscar(string $presentacion, array $criterio, string $ultimos = ''): array
    {
        try {
            $r = $this->pedir('POST', '/layouts/' . rawurlencode($presentacion) . '/_find',
                json_encode(['query' => [$criterio], 'limit' => 500, 'portal' => []] + ($ultimos === '' ? [] : ['sort' => [['fieldName' => $ultimos, 'sortOrder' => 'descend']]]), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (FileMakerError $ex) {
            if ($ex->getCode() === 401) {       // ningún registro coincide
                return [];
            }
            throw $ex;
        }
        return $r['data'] ?? [];
    }

    /** Número de FileMaker, que puede llegar como número, texto con coma o vacío (null). */
    public static function numero(mixed $v): ?float
    {
        $v = str_replace(',', '.', trim((string) $v));
        return is_numeric($v) ? round((float) $v, 2) : null;
    }

    /** La Data API da las fechas en MM/dd/yyyy. Devuelve AAAA-MM-DD. */
    public static function fecha(mixed $v): ?string
    {
        $d = DateTime::createFromFormat('!m/d/Y', trim((string) $v));
        return $d ? $d->format('Y-m-d') : null;
    }

    /**
     * Recorre todos los registros de una presentación, por páginas. Solo lectura.
     * Cada uno: ['fieldData' => [...], 'portalData' => [portal => [...]], 'recordId' => ...]
     * Solo trae las líneas de $portal (hasta 1000 por registro), o ninguna si se omite.
     * $desde: posición del primero (la última es total()).
     */
    public function registros(string $presentacion, ?string $portal = null, int $desde = 1): Generator
    {
        $pagina = 100;
        $opciones = ['portal' => json_encode($portal === null ? [] : [$portal], JSON_UNESCAPED_UNICODE)];
        if ($portal !== null) {
            $opciones["_limit.$portal"] = 1000;
        }
        do {
            try {
                $r = $this->pedir('GET', '/layouts/' . rawurlencode($presentacion) . '/records?'
                    . http_build_query(['_offset' => $desde, '_limit' => $pagina] + $opciones, '', '&', PHP_QUERY_RFC3986));
            } catch (FileMakerError $ex) {
                if (in_array($ex->getCode(), [101, 401], true)) {      // no hay (más) registros
                    return;
                }
                throw $ex;
            }
            yield from $r['data'] ?? [];
            $desde += $pagina;
        } while (count($r['data'] ?? []) === $pagina);
    }

    /** Número total de registros de la tabla de una presentación. */
    public function total(string $presentacion): int
    {
        try {
            $r = $this->pedir('GET', '/layouts/' . rawurlencode($presentacion) . '/records?_limit=1&portal=%5B%5D');
        } catch (FileMakerError $ex) {
            if (in_array($ex->getCode(), [101, 401], true)) {
                return 0;
            }
            throw $ex;
        }
        return (int) ($r['dataInfo']['totalRecordCount'] ?? 0);
    }

    /** Un registro por su recordId, con hasta 1000 líneas de $portal. */
    public function registro(string $presentacion, int $id, ?string $portal = null): array
    {
        $q = ['portal' => json_encode($portal === null ? [] : [$portal])] + ($portal === null ? [] : ["_limit.$portal" => 1000]);
        $r = $this->pedir('GET', '/layouts/' . rawurlencode($presentacion) . "/records/$id?" . http_build_query($q, '', '&', PHP_QUERY_RFC3986));
        return $r['data'][0] ?? throw new FileMakerError('FileMaker no devolvió el registro.');
    }

    /**
     * ESCRIBE: crea un registro y, si se indica, ejecuta después un guion sobre él.
     * Devuelve su recordId. Si el guion falla, el registro ya está creado y se lanza un error.
     */
    public function crear(string $presentacion, array $campos, string $guion = ''): int
    {
        $r = $this->pedir('POST', '/layouts/' . rawurlencode($presentacion) . '/records',
            json_encode(['fieldData' => (object) $campos] + ($guion === '' ? [] : ['script' => $guion]), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $error = (string) ($r['scriptError'] ?? '0');
        if ($guion !== '' && $error !== '0') {
            throw new FileMakerError("Se creó el registro {$r['recordId']}, pero el guion «{$guion}» dio el error $error.", (int) $error);
        }
        return (int) $r['recordId'];
    }

    /**
     * ESCRIBE: cambia campos de un registro, añade $linea a su portal y ejecuta un guion sobre él.
     * Con $modId solo escribe si nadie ha cambiado el registro desde que se leyó (error 306).
     */
    public function editar(string $presentacion, int $id, array $campos, string $portal = '', array $linea = [], string $modId = '', string $guion = ''): void
    {
        $r = $this->pedir('PATCH', '/layouts/' . rawurlencode($presentacion) . "/records/$id",
            json_encode(['fieldData' => (object) $campos] + ($portal === '' ? [] : ['portalData' => [$portal => [$linea]]])
                + ($modId === '' ? [] : ['modId' => $modId]) + ($guion === '' ? [] : ['script' => $guion]), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $error = (string) ($r['scriptError'] ?? '0');
        if ($guion !== '' && $error !== '0') {
            throw new FileMakerError("El guion «{$guion}» dio el error $error.", (int) $error);
        }
    }

    /** Nombres de los guiones del archivo, también dentro de carpetas. */
    public function guiones(): array
    {
        $nombres = [];
        $recorrer = function (array $lista) use (&$recorrer, &$nombres): void {
            foreach ($lista as $g) {
                !empty($g['isFolder']) ? $recorrer($g['folderScriptNames'] ?? []) : $nombres[] = (string) ($g['name'] ?? '');
            }
        };
        $recorrer($this->pedir('GET', '/scripts')['scripts'] ?? []);
        return $nombres;
    }

    /** Cierra la sesión en el servidor (si no, ocupa una conexión hasta que caduca). */
    public function cerrar(): void
    {
        if ($this->token !== null) {
            $token = $this->token;
            $this->token = null;
            $this->enviar('DELETE', $this->base . '/sessions/' . rawurlencode($token), []);
        }
    }

    private function pedir(string $metodo, string $ruta, ?string $cuerpo = null): array
    {
        if ($this->token === null) {
            $r = $this->enviar('POST', $this->base . '/sessions', [$this->basica()], '{}');
            $this->token = $r['token'] ?? throw new FileMakerError('FileMaker no devolvió la sesión.');
        }
        return $this->enviar($metodo, $this->base . $ruta, ['Authorization: Bearer ' . $this->token], $cuerpo);
    }

    private function basica(): string
    {
        return 'Authorization: Basic ' . base64_encode($this->usuario . ':' . $this->clave);
    }

    private function enviar(string $metodo, string $ruta, array $cabeceras, ?string $cuerpo = null): array
    {
        $c = curl_init($this->url . $ruta);
        curl_setopt_array($c, [
            CURLOPT_CUSTOMREQUEST  => $metodo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => [...$cabeceras, 'Content-Type: application/json', 'Accept: application/json'],
        ]);
        if ($cuerpo !== null) {
            curl_setopt($c, CURLOPT_POSTFIELDS, $cuerpo);
        }
        if ($this->ip !== '') {
            $u = parse_url($this->url);
            $puerto = $u['port'] ?? ($u['scheme'] === 'https' ? 443 : 80);
            curl_setopt($c, CURLOPT_RESOLVE, ["{$u['host']}:$puerto:{$this->ip}"]);
        }
        // En macOS, las autoridades del sistema: las que trae XAMPP pueden estar anticuadas
        if (PHP_OS_FAMILY === 'Darwin' && !ini_get('curl.cainfo') && is_readable('/etc/ssl/cert.pem')) {
            curl_setopt($c, CURLOPT_CAINFO, '/etc/ssl/cert.pem');
        }
        $txt = curl_exec($c);
        if (in_array(curl_errno($c), [51, 60], true)) {
            throw new FileMakerError('El certificado del servidor FileMaker no es válido para ' . parse_url($this->url, PHP_URL_HOST)
                . ', así que no se ha enviado la clave. Instala uno en la Admin Console (ver README). Detalle: ' . curl_error($c));
        }
        if ($txt === false) {
            throw new FileMakerError('No se pudo conectar con FileMaker: ' . curl_error($c));
        }
        $http = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $json = json_decode($txt, true);
        if (!is_array($json) || !isset($json['messages'][0]['code'])) {
            throw new FileMakerError("El servidor respondió (HTTP $http) algo que no es la Data API. Comprueba la dirección y que la Data API esté activada.");
        }
        $m = $json['messages'][0];
        if ((string) $m['code'] !== '0') {
            $ayuda = match ((string) $m['code']) {
                '212' => ' Usuario o clave incorrectos, o la cuenta no existe en este archivo o no tiene el privilegio extendido fmrest.',
                '802' => ' Comprueba el nombre del archivo y que esté abierto en el servidor.',
                '104' => ' Ese guion no existe en el archivo.',
                '105' => ' Esa presentación no existe.',
                '301' => ' Alguien tiene ese registro abierto en FileMaker. Vuelve a intentarlo cuando lo cierre.',
                '306' => ' Alguien lo ha cambiado en FileMaker en este momento. Vuelve a intentarlo.',
                '200', '201', '202', '203', '204' => ' La cuenta no tiene permiso para esto en ese archivo: revisa su conjunto de privilegios.',
                default => '',
            };
            throw new FileMakerError("FileMaker, error {$m['code']}: " . ($m['message'] ?? '') . '.' . $ayuda, (int) $m['code']);
        }
        return $json['response'] ?? [];
    }
}

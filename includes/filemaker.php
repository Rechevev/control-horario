<?php
declare(strict_types=1);

/**
 * Conexión con FileMaker Server por su Data API (REST).
 * Se configura en config.php con FM_SERVIDOR, FM_BASE, FM_USUARIO y FM_CLAVE.
 * La cuenta de FileMaker necesita el privilegio extendido fmrest.
 */
final class FileMakerError extends RuntimeException
{
}

final class FileMaker
{
    private string $url;
    private ?string $token = null;

    public function __construct(string $servidor, string $base, private string $usuario, private string $clave)
    {
        // La clave viaja en cada inicio de sesión: solo por HTTPS (http, únicamente en este mismo equipo)
        if (!preg_match('~^(https://|http://(localhost|127\.0\.0\.1)(:\d+)?(/|$))~i', $servidor)) {
            throw new FileMakerError('FM_SERVIDOR debe empezar por https://');
        }
        $this->url = rtrim($servidor, '/') . '/fmi/data/vLatest/databases/' . rawurlencode($base);
    }

    /** ¿Está rellena la configuración? */
    public static function configurado(): bool
    {
        return defined('FM_SERVIDOR') && FM_SERVIDOR !== '' && defined('FM_BASE') && defined('FM_USUARIO') && defined('FM_CLAVE');
    }

    public static function desdeConfig(): self
    {
        return new self(FM_SERVIDOR, FM_BASE, FM_USUARIO, FM_CLAVE);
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

    /** Campos de una presentación: ['campos' => [...], 'portales' => [nombre => [...]]] */
    public function campos(string $presentacion): array
    {
        $r = $this->pedir('GET', '/layouts/' . rawurlencode($presentacion));
        return ['campos' => $r['fieldMetaData'] ?? [], 'portales' => $r['portalMetaData'] ?? []];
    }

    /** Cierra la sesión en el servidor (si no, ocupa una conexión hasta que caduca). */
    public function cerrar(): void
    {
        if ($this->token !== null) {
            $token = $this->token;
            $this->token = null;
            $this->enviar('DELETE', '/sessions/' . rawurlencode($token), []);
        }
    }

    private function pedir(string $metodo, string $ruta): array
    {
        if ($this->token === null) {
            $r = $this->enviar('POST', '/sessions', ['Authorization: Basic ' . base64_encode($this->usuario . ':' . $this->clave)], '{}');
            $this->token = $r['token'] ?? throw new FileMakerError('FileMaker no devolvió la sesión.');
        }
        return $this->enviar($metodo, $ruta, ['Authorization: Bearer ' . $this->token]);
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
        $txt = curl_exec($c);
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
                '212' => ' Usuario o clave incorrectos, o la cuenta no tiene el privilegio extendido fmrest.',
                '802' => ' Comprueba el nombre de la base (FM_BASE) y que esté abierta en el servidor.',
                '105' => ' Esa presentación no existe.',
                default => '',
            };
            throw new FileMakerError("FileMaker, error {$m['code']}: " . ($m['message'] ?? '') . '.' . $ayuda);
        }
        return $json['response'] ?? [];
    }
}

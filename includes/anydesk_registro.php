<?php
declare(strict_types=1);

/**
 * Interpreta el registro de AnyDesk (anydesk.trace) línea a línea.
 * No toca la base de datos: solo convierte texto en eventos de inicio y fin.
 *
 * Una conexión saliente deja, con el mismo proceso y la misma "fibra":
 *   app.service - Received outgoing connection request for address 123456789 (direct).
 *   app.session - 3: Session granted.        <- aceptada: empieza a contar
 *   app.service - Fiber exit (ipc).          <- cerrada
 * Las rechazadas nunca llegan a "Session granted" y las entrantes no tienen la
 * primera línea, así que ninguna de las dos genera eventos. Las horas van en UTC.
 */
final class RegistroAnydesk
{
    private const LINEA = '/^\s*\w+\s+(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\.\d+\s+lsvc\s+\S+\s+(\d+)\s+\d+\s+(?:(\d+)\s+)?(\S+) - (.*)$/';

    /** $estado: ['pid', 'hora', 'pedidas' => [clave => dirección], 'abiertas' => [...]] */
    public function __construct(private array $estado = [])
    {
        $this->estado += ['pid' => null, 'hora' => null, 'pedidas' => [], 'abiertas' => []];
    }

    public function estado(): array
    {
        return $this->estado;
    }

    /** Eventos de una línea: [['tipo' => 'inicio'|'fin', 'clave', 'direccion', 'hora' (UTC)], ...] */
    public function linea(string $linea): array
    {
        if (!preg_match(self::LINEA, rtrim($linea), $m)) {
            return [];
        }
        [, $hora, $pid, $fibra, $modulo, $texto] = $m;
        $eventos = [];

        // AnyDesk se reinició sin cerrar sus sesiones: terminaron, como tarde, con su última línea
        if ($this->estado['pid'] !== null && $this->estado['pid'] !== $pid) {
            foreach ($this->estado['abiertas'] as $clave => $direccion) {
                $eventos[] = $this->evento('fin', $clave, $direccion, $this->estado['hora']);
            }
            $this->estado['pedidas'] = $this->estado['abiertas'] = [];
        }
        $this->estado['pid']  = $pid;
        $this->estado['hora'] = $hora;

        $clave = "$pid:$fibra";
        if ($modulo === 'app.service' && preg_match('/^Received outgoing connection request for address (.+?)(?: \([^()]*\))?\.$/', $texto, $d)) {
            $this->estado['pedidas'][$clave] = $d[1];
        } elseif ($modulo === 'app.session' && str_ends_with($texto, 'Session granted.') && isset($this->estado['pedidas'][$clave])) {
            $direccion = $this->estado['pedidas'][$clave];
            unset($this->estado['pedidas'][$clave]);
            $this->estado['abiertas'][$clave] = $direccion;
            $eventos[] = $this->evento('inicio', $clave, $direccion, $hora);
        } elseif (($modulo === 'app.service' && str_starts_with($texto, 'Fiber exit'))
               || ($modulo === 'app.session' && str_ends_with($texto, 'Processing done.'))) {
            if (isset($this->estado['abiertas'][$clave])) {
                $eventos[] = $this->evento('fin', $clave, $this->estado['abiertas'][$clave], $hora);
            }
            unset($this->estado['pedidas'][$clave], $this->estado['abiertas'][$clave]);
        }
        return $eventos;
    }

    private function evento(string $tipo, string $clave, string $direccion, string $hora): array
    {
        return ['tipo' => $tipo, 'clave' => $clave, 'direccion' => $direccion, 'hora' => $hora];
    }
}

/**
 * Lee solo lo añadido al registro desde la última vez.
 * AnyDesk recorta el principio del archivo cuando crece: si la última línea leída
 * ya no está donde estaba, se busca en el contenido nuevo y se sigue desde ahí.
 */
final class LectorRegistro
{
    /** $estado: ['pos' => byte siguiente a la última línea leída, 'ultima' => esa línea con su salto] */
    public function __construct(private string $ruta, private array $estado = [])
    {
        $this->estado += ['pos' => 0, 'ultima' => ''];
    }

    public function estado(): array
    {
        return $this->estado;
    }

    /** Se coloca al final: lo anterior a la instalación no se importa. */
    public function irAlFinal(): void
    {
        $this->nuevas();
    }

    /** @return string[] líneas completas nuevas */
    public function nuevas(): array
    {
        clearstatcache(true, $this->ruta);
        if (!is_file($this->ruta) || !($f = @fopen($this->ruta, 'rb'))) {
            return [];
        }
        try {
            $ultima = $this->estado['ultima'];
            $pos = $this->estado['pos'];
            $tam = fstat($f)['size'];
            $sigue = $ultima === '';
            if (!$sigue && $tam >= $pos) {
                fseek($f, $pos - strlen($ultima));
                $sigue = fread($f, strlen($ultima)) === $ultima;
            }
            if ($sigue && $tam === $pos) {
                return [];
            }
            if ($sigue) {
                fseek($f, $pos);
                $txt = (string) stream_get_contents($f);
            } else {                                        // recortado o sustituido
                rewind($f);
                $txt = (string) stream_get_contents($f);
                $i = strrpos($txt, $ultima);
                $pos = $i === false ? 0 : $i + strlen($ultima);
                $txt = substr($txt, $pos);
                if ($i === false) {                         // tampoco está: descartar lo ya visto por hora
                    $txt = $this->posteriores($txt, $pos);
                }
            }
        } finally {
            fclose($f);
        }
        $fin = strrpos($txt, "\n");
        if ($fin === false) {                               // línea a medio escribir
            return [];
        }
        $txt = substr($txt, 0, $fin + 1);
        $lineas = explode("\n", substr($txt, 0, -1));
        $this->estado = ['pos' => $pos + strlen($txt), 'ultima' => end($lineas) . "\n"];
        return $lineas;
    }

    /** Deja solo las líneas con hora posterior a la última leída y ajusta $pos. */
    private function posteriores(string $txt, int &$pos): string
    {
        $hora = '/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\.\d+/';
        if (!preg_match($hora, $this->estado['ultima'], $ref)) {
            return $txt;
        }
        $i = 0;
        while (($j = strpos($txt, "\n", $i)) !== false) {
            if (preg_match($hora, substr($txt, $i, $j - $i), $m) && $m[0] > $ref[0]) {
                break;
            }
            $i = $j + 1;
        }
        $pos += $i;
        return substr($txt, $i);
    }
}

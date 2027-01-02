<?php
/**
 * Interruptor para que la aplicación escriba en los archivos reales de FileMaker.
 *
 *   php scripts/filemaker/escritura_real.php comprobar    mira si está todo listo. Solo lee
 *   php scripts/filemaker/escritura_real.php activar      comprueba, pide confirmación y la enciende
 *   php scripts/filemaker/escritura_real.php desactivar   la apaga. Lo ya escrito se queda en FileMaker
 *   php scripts/filemaker/escritura_real.php resumen      lo que la app ha escrito, por si hay que revisarlo
 *
 * Nunca escribe en FileMaker: solo cambia FM_ESCRIBIR_REAL en config/config.php.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Solo desde la terminal.\n");
}
$config = __DIR__ . '/../../config/config.php';
$orden = $argv[1] ?? '';
if (!is_file($config) || !in_array($orden, ['comprobar', 'activar', 'desactivar', 'resumen'], true)) {
    exit(is_file($config) ? "Uso: php scripts/filemaker/escritura_real.php comprobar | activar | desactivar | resumen\n" : "Falta config/config.php.\n");
}
require $config;
require __DIR__ . '/../../includes/filemaker.php';
require __DIR__ . '/../../includes/filemaker_escritura.php';
require __DIR__ . '/comun_config.php';
require __DIR__ . '/../anydesk/comun.php';

if (is_file(__DIR__ . '/../../config/config.real.php') || fmPruebas() || str_ends_with(DB_NAME, '_pruebas')) {
    exit("Estás en modo de pruebas. Sal antes: php scripts/filemaker/modo_pruebas.php desactivar\n");
}

/** Cambia el interruptor. Devuelve si ha podido. */
function ponerEscritura(string $config, bool $valor): bool
{
    $original = (string) file_get_contents($config);
    $valores = ['FM_ESCRIBIR_REAL' => $valor];
    if (file_put_contents($config, ponerConstantes($original, $valores)) !== false && configCumple($config, $valores)) {
        return true;
    }
    file_put_contents($config, $original);
    return false;
}

$encendida = defined('FM_ESCRIBIR_REAL') && FM_ESCRIBIR_REAL === true;
if ($orden === 'desactivar') {
    if ($encendida && !ponerEscritura($config, false)) {
        exit("No se ha podido cambiar config/config.php. Pon ahí a mano: const FM_ESCRIBIR_REAL = false;\n");
    }
    exit("Escritura real apagada: la aplicación solo lee FileMaker. Lo ya escrito sigue allí; para verlo: escritura_real.php resumen\n");
}

try {
    $pdo = conectarBD();
    if ($orden === 'resumen') {
        $filas = $pdo->query(
            "SELECT f.id, f.inicio, f.tipo, l.bono_id, l.numero, l.estado, l.actualizado_en FROM fm_lineas l JOIN fichajes f ON f.id = l.fichaje_id
              WHERE l.estado <> 'pendiente' ORDER BY l.actualizado_en"
        )->fetchAll();
        foreach ($filas as $l) {
            $que = $l['bono_id'] ? 'línea en el bono' : ($l['tipo'] === 'tarifa_plana' ? 'línea en la tarifa plana' : 'parte');
            printf("  %s  %s %s  (intervención %d, del %s)%s\n", date('d/m/Y H:i', strtotime($l['actualizado_en'])), $que, $l['numero'] ?? '(número sin leer)', $l['id'],
                date('d/m/Y', strtotime($l['inicio'])), $l['estado'] === 'enviando' ? '  SIN CONFIRMAR' : '');
        }
        exit(count($filas) . " anotaciones de la app en FileMaker. Los bonos nuevos y sus albaranes se ven en la página Bonos.\n");
    }

    $fallos = 0;
    $ver = function (bool $bien, string $texto) use (&$fallos): void {
        $fallos += $bien ? 0 : 1;
        echo ($bien ? '  BIEN  ' : '  FALTA ') . $texto . "\n";
    };
    echo "=== APLICACIÓN ===\n";
    $ver(defined('FM_BONOS') && FM_BONOS === true, 'La app lee los bonos de FileMaker (FM_BONOS)');
    $columnas = $pdo->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['004' => 'bonos.fm_id', '005' => 'fm_lineas.estado', '006' => 'fichajes.motivo', '007' => 'fichajes.con_parte', '008' => 'fichajes.lugar', '009' => 'fichajes.personal', '010' => 'clientes.archivado'] as $n => $columna) {
        $ver(in_array($columna, $columnas, true), "Migración $n en " . DB_NAME);
    }

    echo "\n=== FILEMAKER (archivos reales, solo lectura) ===\n";
    $linea = fn (string $portal, array $campos) => [$portal => array_map(fn ($c) => "$portal::$c", $campos)];
    $necesita = [
        'clientes'      => ['ClienteLista', ['__pKCliente', 'NombreEmpresa'], []],
        'bonos'         => ['BonosDeClientes', ['numeroBono', 'id_Cliente', 'LimiteHorasBono', 'horasTotales', 'isEstadoBono', 'id_Albaran'],
                            $linea('bono_lineasBONO', ['FechaTrabajo', 'HoraTrabajo', 'Descripcion', 'id_Tecnico'])],
        'tarifasplanas' => ['TarifasPlanas', ['__pKTarifaPlana', '_fKCliente', 'FechaInicio', 'FechaFinalizacion', 'HorasTotales', 'isEstadoTarifa', 'Tipo'],
                            $linea('TarifaPlana_Lineas', ['FechaTrabajo', 'HoraTrabajo', 'Descripcion', 'id_Tecnico', 'TipoActuacion'])],
        'albaran'       => ['Albaranes', ['id', 'id_Cliente', 'LimiteHorasBono', 'id_Bono', 'id_Tecnico', 'baseImponible_IVA_21', 'baseImponible_IVA_0', 'Importe_TOTAL'],
                            [FM_PORTAL_ALBARAN => [FM_PORTAL_ALBARAN . '::PrecioDeCoste_x_Unidades']]],
        'partes'        => [FM_PARTES_PRESENTACION, ['_PK_IDParte', '_FK_IDCliente', 'fechaRecepcion', 'FechaCierre', 'TipoAsistencia', 'Sede', 'idTecnico', 'Diagnostico',
                            'TrabajoEfectuado', 'Horas', 'PrecioXHora', 'Garantia', 'isFacturado', 'numeroSalidasTaller', 'SalidaTaller', 'ImporteTotal_SinIVA', 'ImporteTotal_ConIVA'], []],
        'movim'         => [null, [], []],
        'gtarifas'      => [null, [], []],
    ];
    foreach ($necesita as $archivo => [$presentacion, $campos, $portales]) {
        $fm = null;
        try {
            $fm = FileMaker::desdeConfig($archivo);
            if ($presentacion === null) {
                $fm->presentaciones();
                $ver(true, "$archivo: la cuenta entra");
                continue;
            }
            $hay = $fm->campos($presentacion);
            $faltan = array_diff($campos, array_column($hay['campos'], 'name'));
            foreach ($portales as $portal => $suyos) {
                $faltan = [...$faltan, ...array_diff($suyos, array_column($hay['portales'][$portal] ?? [], 'name'))];
            }
            $ver(!$faltan, "$archivo: presentación $presentacion" . ($faltan ? '. No ve estos campos: ' . implode(', ', $faltan) : ', con todos los campos'));
            if ($archivo === 'albaran') {
                $ver(in_array(FM_GUION_ALBARAN, $fm->guiones(), true), 'albaran: guion ' . FM_GUION_ALBARAN);
            }
        } catch (FileMakerError $ex) {
            $ver(false, "$archivo: " . $ex->getMessage());
        } finally {
            try {
                $fm?->cerrar();
            } catch (FileMakerError) {
            }
        }
    }

    echo "\n=== PARA TENER EN CUENTA ===\n";
    if (!array_diff(['usuarios.fm_tecnico', 'fm_lineas.estado', 'fichajes.lugar'], $columnas)) {
        $sin = (int) $pdo->query('SELECT COUNT(*) FROM usuarios WHERE fm_tecnico IS NULL')->fetchColumn();
        $antes = (int) $pdo->query("SELECT COUNT(DISTINCT bc.fichaje_id) FROM bono_consumos bc JOIN bonos b ON b.id = bc.bono_id AND b.fm_id IS NOT NULL
            JOIN fichajes f ON f.id = bc.fichaje_id WHERE bc.anotado = 0 AND f.fin IS NOT NULL")->fetchColumn();
        echo "  Usuarios sin id de técnico: $sin (se les pregunta al cerrar su primera intervención).\n";
        echo "  Intervenciones de bono sin anotar: $antes." . ($antes ? " Si ya las pasaste a mano a FileMaker, márcalas antes como «Anotado» en la ficha del bono: si no, se podrían anotar dos veces.\n" : "\n");
    }
    echo "  Esto no puede comprobar si la cuenta tiene permiso para crear y modificar: míralo en Gestionar > Seguridad de cada archivo.\n";
} catch (PDOException $ex) {
    exit('Error con la base de datos: ' . $ex->getMessage() . "\n");
}

if ($fallos) {
    exit("\nFaltan $fallos cosas. No se ha cambiado nada.\n");
}
if ($orden === 'comprobar') {
    exit("\nTodo listo. La escritura real está " . ($encendida ? 'encendida' : 'apagada') . ".\n");
}
if ($encendida) {
    exit("\nLa escritura real ya estaba encendida.\n");
}
echo "\nA partir de ahora, al cerrar una intervención la app escribirá en los archivos REALES de FileMaker.\n"
    . "¿Has hecho la copia de seguridad y revisado los permisos? Escribe ACTIVAR para seguir: ";
if (trim((string) fgets(STDIN)) !== 'ACTIVAR') {
    exit("No se ha cambiado nada.\n");
}
exit(ponerEscritura($config, true)
    ? "Escritura real encendida. Para apagarla: php scripts/filemaker/escritura_real.php desactivar\n"
    : "No he sabido cambiar config/config.php y lo he dejado como estaba.\n");

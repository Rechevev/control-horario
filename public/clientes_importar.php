<?php
/**
 * Importación de clientes desde Excel (.xlsx) o CSV. Solo admin.
 *  Paso 1: subir el archivo.  Paso 2: revisar columnas y vista previa.  Paso 3: importar.
 */
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/importar.php';
requireAdmin();
if (fmActivo()) {
    flash('warning', 'Los clientes se traen de FileMaker: pulsa «Sincronizar».');
    redirect('clientes_sincronizar.php');
}

// Plantilla CSV de ejemplo
if (isset($_GET['plantilla'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="plantilla_clientes.csv"');
    echo "\xEF\xBB\xBF" . "Nombre;NIF;Email;Teléfono;Notas\r\n"
        . "Ejemplo Servicios SL;B12345678;info@ejemplo.es;600 000 000;Cliente de mantenimiento\r\n";
    exit;
}

if (isset($_GET['cancelar'])) {
    unset($_SESSION['import_clientes']);
    redirect('clientes_importar.php');
}

$paso = 1;
$resultado = null;
$datos = $_SESSION['import_clientes'] ?? null;

if (isPost() && input('paso') === 'subir') {
    $arch = $_FILES['archivo'] ?? null;
    try {
        if (!$arch || $arch['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException($arch && in_array($arch['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'El archivo es demasiado grande.' : 'Selecciona un archivo.');
        }
        if ($arch['size'] > 5 * 1024 * 1024) {
            throw new RuntimeException('El archivo supera los 5 MB.');
        }
        $filas = leerHojaCalculo($arch['tmp_name'], (string) $arch['name']);
        if (!$filas) {
            throw new RuntimeException('El archivo está vacío.');
        }
        $mapa = detectarColumnas($filas[0]);
        $conEncabezado = $mapa['nombre'] !== null;
        if (!$conEncabezado) {
            $mapa['nombre'] = 0;               // sin encabezados reconocibles: 1.ª columna = nombre
        }
        $_SESSION['import_clientes'] = [
            'archivo' => (string) $arch['name'], 'filas' => $filas, 'mapa' => $mapa, 'encabezado' => $conEncabezado,
        ];
        redirect('clientes_importar.php');
    } catch (RuntimeException $ex) {
        flash('danger', $ex->getMessage());
        redirect('clientes_importar.php');
    }
}

if (isPost() && input('paso') === 'confirmar' && $datos) {
    $numCols = max(array_map('count', $datos['filas']));
    $mapa = [];
    foreach (array_keys(IMPORT_CAMPOS) as $campo) {
        $v = $_POST['col'][$campo] ?? '';
        $mapa[$campo] = ($v !== '' && ctype_digit((string) $v) && (int) $v < $numCols) ? (int) $v : null;
    }
    $saltarPrimera = isset($_POST['encabezado']);
    $actualizar = input('duplicados') === 'actualizar';

    if ($mapa['nombre'] === null) {
        flash('danger', 'Indica qué columna contiene el nombre del cliente.');
        redirect('clientes_importar.php');
    }

    $res = ['creados' => 0, 'actualizados' => 0, 'omitidos' => 0, 'errores' => []];
    $vistos = [];
    $celda = fn (array $fila, string $campo) => $mapa[$campo] === null ? '' : trim((string) ($fila[$mapa[$campo]] ?? ''));

    db()->beginTransaction();
    try {
        foreach ($datos['filas'] as $n => $fila) {
            if ($n === 0 && $saltarPrimera) {
                continue;
            }
            $linea = $n + 1;
            $nombre = mb_substr(preg_replace('/\s+/u', ' ', $celda($fila, 'nombre')), 0, 190);
            if ($nombre === '') {
                if (implode('', $fila) !== '') {
                    $res['errores'][] = "Fila $linea: sin nombre.";
                }
                continue;
            }
            $nif = mb_strtoupper(str_replace([' ', '-', '.'], '', $celda($fila, 'nif')));
            $email = $celda($fila, 'email');
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $res['errores'][] = "Fila $linea ($nombre): email no válido, se importa sin email.";
                $email = '';
            }
            $clave = $nif !== '' ? "nif:$nif" : 'nombre:' . mb_strtolower($nombre);
            if (isset($vistos[$clave])) {
                $res['omitidos']++;                      // repetido dentro del propio archivo
                continue;
            }
            $vistos[$clave] = true;

            $v = [':n' => $nombre, ':nif' => $nif ?: null, ':e' => $email ?: null,
                  ':t' => mb_substr($celda($fila, 'telefono'), 0, 40) ?: null, ':no' => $celda($fila, 'notas') ?: null];

            // ¿Ya existe? Primero por NIF, después por nombre
            $existe = $nif !== '' ? query('SELECT id FROM clientes WHERE nif = :nif AND personal_de IS NULL LIMIT 1', [':nif' => $nif])->fetchColumn() : false;
            $existe = $existe ?: query('SELECT id FROM clientes WHERE nombre = :n AND personal_de IS NULL LIMIT 1', [':n' => $nombre])->fetchColumn();

            if ($existe) {
                if (!$actualizar) {
                    $res['omitidos']++;
                    continue;
                }
                // Solo se rellenan/actualizan los campos que vienen con valor en el archivo
                $choque = query('SELECT 1 FROM clientes WHERE nombre = :n AND id <> :id AND personal_de IS NULL', [':n' => $nombre, ':id' => $existe])->fetchColumn();
                query(
                    'UPDATE clientes SET nombre = IF(:choque = 1, nombre, :n), nif = COALESCE(:nif, nif), email = COALESCE(:e, email),
                            telefono = COALESCE(:t, telefono), notas = COALESCE(:no, notas), activo = 1, archivado = 0
                      WHERE id = :id',
                    $v + [':choque' => $choque ? 1 : 0, ':id' => $existe]
                );
                $res['actualizados']++;
            } else {
                query('INSERT INTO clientes (nombre, nif, email, telefono, notas, creado_por) VALUES (:n, :nif, :e, :t, :no, :u)',
                    $v + [':u' => currentUserId()]);
                $res['creados']++;
            }
        }
        db()->commit();
    } catch (Throwable $ex) {
        db()->rollBack();
        error_log('Importación de clientes: ' . $ex->getMessage());
        flash('danger', 'La importación se ha cancelado por un error y no se ha guardado nada.' . (APP_ENV === 'local' ? ' ' . $ex->getMessage() : ''));
        redirect('clientes_importar.php');
    }
    unset($_SESSION['import_clientes']);
    $resultado = $res;
    $paso = 3;
} elseif ($datos) {
    $paso = 2;
}

$sinSelector = true;
$pageTitle = 'Importar clientes';
require __DIR__ . '/../templates/header.php';
?>
<ol class="steps">
  <li class="<?= $paso >= 1 ? 'done' : '' ?> <?= $paso === 1 ? 'current' : '' ?>"><span>1</span> Subir archivo</li>
  <li class="<?= $paso >= 2 ? 'done' : '' ?> <?= $paso === 2 ? 'current' : '' ?>"><span>2</span> Revisar columnas</li>
  <li class="<?= $paso === 3 ? 'done current' : '' ?>"><span>3</span> Resultado</li>
</ol>

<?php if ($paso === 1): ?>
<section class="card narrow">
  <form method="post" enctype="multipart/form-data" class="form">
    <?= csrfField() ?>
    <input type="hidden" name="paso" value="subir">
    <label class="dropzone">
      <?= icon('upload') ?>
      <strong>Elige un archivo Excel (.xlsx) o CSV</strong>
      <span class="muted small">Máximo 5 MB y <?= number_format(IMPORT_MAX_FILAS, 0, ',', '.') ?> filas. Se lee la primera hoja.</span>
      <input type="file" name="archivo" accept=".xlsx,.csv,.txt" required data-file-name>
      <span class="file-name" data-file-label></span>
    </label>
    <ul class="checklist small">
      <li><?= icon('check') ?> La primera fila puede llevar encabezados: <em>Nombre, NIF, Email, Teléfono, Notas</em> (se reconocen también «Cliente», «Razón social», «CIF», «Correo»…).</li>
      <li><?= icon('check') ?> Solo el nombre es obligatorio. Los duplicados se detectan por NIF y, si no hay, por nombre.</li>
      <li><?= icon('check') ?> En el siguiente paso podrás revisar y cambiar qué columna es cada dato antes de importar.</li>
    </ul>
    <div class="form-actions">
      <a href="clientes_importar.php?plantilla=1" class="btn btn-ghost"><?= icon('download') ?> Descargar plantilla CSV</a>
      <button class="btn btn-primary">Continuar</button>
    </div>
  </form>
</section>

<?php elseif ($paso === 2):
    $filas = $datos['filas'];
    $numCols = max(array_map('count', $filas));
    $enc = $datos['encabezado'] ? $filas[0] : [];
    $nombreCol = fn (int $i) => 'Columna ' . ($i < 26 ? chr(65 + $i) : (string) ($i + 1)) . (isset($enc[$i]) && $enc[$i] !== '' ? ' · ' . $enc[$i] : '');
    $previa = array_slice($filas, $datos['encabezado'] ? 1 : 0, 12);
    $totalFilas = count($filas) - ($datos['encabezado'] ? 1 : 0);
?>
<section class="card">
  <form method="post" class="form">
    <?= csrfField() ?>
    <input type="hidden" name="paso" value="confirmar">
    <div class="card-head">
      <h3><?= e($datos['archivo']) ?> <span class="muted">· <?= $totalFilas ?> filas</span></h3>
      <a href="clientes_importar.php?cancelar=1" class="btn btn-sm btn-ghost">Cambiar archivo</a>
    </div>

    <div class="map-grid">
      <?php foreach (IMPORT_CAMPOS as $campo => $def): ?>
        <div class="field">
          <label for="col_<?= e($campo) ?>"><?= e($def['label']) ?><?= $campo === 'nombre' ? ' *' : '' ?></label>
          <select id="col_<?= e($campo) ?>" name="col[<?= e($campo) ?>]">
            <option value="">— No importar —</option>
            <?php for ($i = 0; $i < $numCols; $i++): ?>
              <option value="<?= $i ?>" <?= $datos['mapa'][$campo] === $i ? 'selected' : '' ?>><?= e($nombreCol($i)) ?></option>
            <?php endfor; ?>
          </select>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="options-row">
      <label class="switch"><input type="checkbox" name="encabezado" value="1" <?= $datos['encabezado'] ? 'checked' : '' ?>><span></span> La primera fila son encabezados</label>
      <div class="radio-group">
        <span class="muted">Si el cliente ya existe:</span>
        <label><input type="radio" name="duplicados" value="omitir" checked> Omitirlo</label>
        <label><input type="radio" name="duplicados" value="actualizar"> Completar sus datos</label>
      </div>
    </div>

    <h4 class="muted small">Vista previa (primeras filas)</h4>
    <div class="table-wrap">
      <table class="table table-compact">
        <thead><tr><th>#</th><?php for ($i = 0; $i < $numCols; $i++): ?><th><?= e($nombreCol($i)) ?></th><?php endfor; ?></tr></thead>
        <tbody>
          <?php foreach ($previa as $k => $fila): ?>
            <tr><td class="muted"><?= $k + ($datos['encabezado'] ? 2 : 1) ?></td>
              <?php for ($i = 0; $i < $numCols; $i++): ?><td><?= e(mb_strimwidth((string) ($fila[$i] ?? ''), 0, 40, '…')) ?></td><?php endfor; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div class="form-actions">
      <a href="clientes_importar.php?cancelar=1" class="btn btn-ghost">Cancelar</a>
      <button class="btn btn-primary"><?= icon('upload') ?> Importar <?= $totalFilas ?> filas</button>
    </div>
  </form>
</section>

<?php else: ?>
<section class="card narrow">
  <div class="stats compact">
    <div class="stat"><span class="stat-icon ok"><?= icon('plus') ?></span><span class="stat-body"><small>Creados</small><strong><?= $resultado['creados'] ?></strong></span></div>
    <div class="stat"><span class="stat-icon"><?= icon('edit') ?></span><span class="stat-body"><small>Actualizados</small><strong><?= $resultado['actualizados'] ?></strong></span></div>
    <div class="stat"><span class="stat-icon warn"><?= icon('repeat') ?></span><span class="stat-body"><small>Omitidos</small><strong><?= $resultado['omitidos'] ?></strong></span></div>
  </div>
  <?php if ($resultado['errores']): ?>
    <div class="alert alert-warning">
      <strong>Avisos (<?= count($resultado['errores']) ?>):</strong>
      <ul><?php foreach (array_slice($resultado['errores'], 0, 15) as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
      <?php if (count($resultado['errores']) > 15): ?><p>…y <?= count($resultado['errores']) - 15 ?> más.</p><?php endif; ?>
    </div>
  <?php endif; ?>
  <div class="form-actions">
    <a href="clientes_importar.php" class="btn btn-ghost">Importar otro archivo</a>
    <a href="clientes.php" class="btn btn-primary">Ver clientes</a>
  </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../templates/footer.php';

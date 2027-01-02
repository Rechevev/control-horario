<?php
/**
 * Selector del tipo de intervención en los formularios de fichaje.
 * @var string $tipoSel   tipo elegido o detectado ('' = aún no hay cliente)
 * @var array  $cobroSel  resultado de cobroCliente() (vacío si aún no hay cliente)
 * @var bool   $tipoAuto  true: solo pregunta facturable o garantía, y el bono o la tarifa plana
 *                        se detectan por el cliente. false: los cuatro tipos (corregir un fichaje).
 */
$__texto = $cobroSel ? textoDestino($cobroSel) : '';
$__gar = fmActivo() ? 'Sin coste. Al cerrar se pregunta si se crea un parte.' : '';
$__tipos = $tipoAuto ? array_intersect_key(TIPOS_FICHAJE, ['facturable' => 1, 'garantia' => 1]) : TIPOS_FICHAJE;
$__sel = $tipoAuto && $tipoSel !== 'garantia' ? 'facturable' : $tipoSel;
?>
<div class="field" data-solo-laboral <?= ($ambitoPersonal ?? false) ? 'hidden' : '' ?>>
  <label for="tipo"><?= $tipoAuto ? '¿Facturable o en garantía?' : 'Tipo de intervención' ?></label>
  <select id="tipo" name="tipo" data-tipo <?= $tipoAuto ? 'data-destino="' . e($cobroSel['tipo'] ?? '') . '"' : '' ?> <?= fmActivo() ? 'data-fm' : '' ?>>
    <?php foreach ($__tipos as $__k => $__v): ?>
      <option value="<?= e($__k) ?>" <?= $__sel === $__k ? 'selected' : '' ?>><?= e($__v) ?></option>
    <?php endforeach; ?>
  </select>
  <small class="hint" data-saldo data-garantia="<?= e($__gar) ?>" <?= ($tipoSel === 'garantia' ? $__gar : $__texto) === '' ? 'hidden' : '' ?>><?= e($tipoSel === 'garantia' ? $__gar : $__texto) ?></small>
</div>

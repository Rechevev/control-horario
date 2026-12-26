<?php
/**
 * Selector del tipo de intervención en los formularios de fichaje.
 * @var string $tipoSel   tipo elegido ('' = el propuesto para el cliente)
 * @var array  $cobroSel  resultado de cobroCliente() (vacío si aún no hay cliente)
 */
$__saldo = $cobroSel ? textoSaldo($cobroSel['saldo'], $cobroSel['bonos']) : '';
?>
<div class="field">
  <label for="tipo">Tipo de intervención</label>
  <select id="tipo" name="tipo" data-tipo>
    <?php if ($tipoSel === ''): ?><option value="">Según el cliente</option><?php endif; ?>
    <?php foreach (TIPOS_FICHAJE as $__k => $__v): ?>
      <option value="<?= e($__k) ?>" <?= $tipoSel === $__k ? 'selected' : '' ?>><?= e($__v) ?></option>
    <?php endforeach; ?>
  </select>
  <small class="hint" data-saldo <?= $__saldo === '' ? 'hidden' : '' ?>><?= e($__saldo) ?></small>
</div>

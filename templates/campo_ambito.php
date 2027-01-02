<?php
/**
 * Laboral o personal. Lo personal se queda en la base de datos de la app: ni se consulta ni se escribe en FileMaker.
 * @var bool $ambitoPersonal  opción marcada
 */
?>
<fieldset class="ambito">
  <legend>¿Laboral o personal?</legend>
  <label><input type="radio" name="ambito" value="laboral" <?= $ambitoPersonal ? '' : 'checked' ?>><span>Laboral</span></label>
  <label><input type="radio" name="ambito" value="personal" <?= $ambitoPersonal ? 'checked' : '' ?>><span>Personal</span></label>
  <small class="hint" data-solo-personal <?= $ambitoPersonal ? '' : 'hidden' ?>>Solo lo ves tú y no pasa por FileMaker.</small>
</fieldset>

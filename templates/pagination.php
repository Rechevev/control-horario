<?php
/** Requiere $pagina, $totalPaginas. */
if (($totalPaginas ?? 1) > 1): ?>
<nav class="pagination" aria-label="Paginación">
  <a class="btn btn-sm btn-ghost <?= $pagina <= 1 ? 'disabled' : '' ?>" href="<?= e(urlWith(['pagina' => max(1, $pagina - 1)])) ?>">‹ Anterior</a>
  <span>Página <?= (int) $pagina ?> de <?= (int) $totalPaginas ?></span>
  <a class="btn btn-sm btn-ghost <?= $pagina >= $totalPaginas ? 'disabled' : '' ?>" href="<?= e(urlWith(['pagina' => min($totalPaginas, $pagina + 1)])) ?>">Siguiente ›</a>
</nav>
<?php endif;

<?php require __DIR__ . '/header.php'; ?>
<section class="empty-state error-state">
  <div class="error-code"><?= (int) $errorCode ?></div>
  <h2><?= e($pageTitle) ?></h2>
  <?php if ($errorMsg): ?><p><?= e($errorMsg) ?></p><?php endif; ?>
  <a href="index.php" class="btn btn-primary">Volver al inicio</a>
</section>
<?php require __DIR__ . '/footer.php'; ?>

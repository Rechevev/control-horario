<?php if (currentUser()): ?>
    </main>
    <footer class="footer">
      <span><?= e(APP_NAME) ?> · <?= date('Y') ?></span>
    </footer>
  </div>
</div>
<?php else: ?>
</div>
<?php endif; ?>
</body>
</html>

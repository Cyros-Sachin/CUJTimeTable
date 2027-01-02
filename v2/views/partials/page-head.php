<?php
/** @var array $page */
if ($page['key'] === 'home') return; // Home has its own heading
?>
<div class="page-head">
  <div>
    <?php if ($page['parent'] === 'setup'): ?><a class="back-link" href="/admin"><i class="bi bi-arrow-left me-1"></i>Setup</a><?php endif; ?>
    <h1><?= e($page['title']) ?></h1>
    <?php if ($page['hint']): ?><p><?= e($page['hint']) ?></p><?php endif; ?>
  </div>
  <div class="page-status" id="rosterStatus"></div>
</div>

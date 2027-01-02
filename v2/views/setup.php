<?php

use App\Core\Pages;

foreach (Pages::SETUP_GROUPS as $group => $heading): ?>
<section class="mb-4">
  <h2 class="h6 fw-semibold mb-2"><?= e($heading) ?></h2>
  <div class="link-cards">
    <?php foreach (Pages::all() as $p): if (($p['setup_group'] ?? null) !== $group) continue; ?>
    <a class="card-surface link-card" href="<?= e($p['path']) ?>">
      <i class="bi <?= e($p['icon']) ?>" aria-hidden="true"></i>
      <b><?= e($p['label']) ?></b>
      <span><?= e($p['hint']) ?></span>
    </a>
    <?php endforeach; ?>
  </div>
</section>
<?php endforeach; ?>

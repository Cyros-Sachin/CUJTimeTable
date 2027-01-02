<?php /** @var array $page */ ?>
<div class="mb-4">
  <nav class="nav nav-pills" aria-label="What to print">
    <a class="nav-link <?= $page['key'] === 'print-program' ? 'active' : '' ?>" href="/datesheets/program">Whole programme</a>
    <a class="nav-link <?= $page['key'] === 'print-single' ? 'active' : '' ?>" href="/datesheets/print">One semester or one day</a>
  </nav>
</div>

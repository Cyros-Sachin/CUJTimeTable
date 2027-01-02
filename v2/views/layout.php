<?php
/** @var array $page one entry of App\Core\Pages */
/** @var string $pageTitle */
/** @var array $user */
/** @var string $content */

use App\Core\View;

$asset = static fn (string $path): string => '/assets/' . $path . '?v=' . (int) @filemtime(__DIR__ . '/../public/assets/' . $path);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <meta name="csrf-token" content="<?= e(csrf_token()) ?>" />
  <title><?= e($pageTitle) ?> · CUJ Examinations</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link href="https://fonts.googleapis.com/css2?family=Mukta:wght@400;500;600;700&display=swap" rel="stylesheet" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" />
  <link href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css" rel="stylesheet" />
  <link href="<?= e($asset('css/app.css')) ?>" rel="stylesheet" />
</head>
<body>
  <a class="skip-link" href="#main">Skip to the page</a>
  <div class="app-shell">
    <?= View::renderPartial('partials/sidebar', ['page' => $page, 'user' => $user]) ?>
    <div class="app-main">
      <?= View::renderPartial('partials/topbar', ['page' => $page, 'user' => $user]) ?>
      <main class="app-content" id="main">
        <?= View::renderPartial('partials/page-head', ['page' => $page]) ?>
        <?= View::renderPartial('partials/flash') ?>
        <?= $content ?>
      </main>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
  <?php if (!empty($page['script'])): ?>
  <script type="module" src="<?= e($asset('js/' . $page['script'])) ?>"></script>
  <?php endif; ?>
</body>
</html>

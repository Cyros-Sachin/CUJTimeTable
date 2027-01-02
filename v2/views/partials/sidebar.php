<?php
/** @var array $page */
/** @var array $user */

use App\Core\Pages;

$menu = Pages::menu($user['role']);
$current = $page['parent'] ?: $page['key'];
$link = static function (string $key, array $p) use ($current): string {
    $on = $key === $current;
    return '<a class="nav-link-app' . ($on ? ' active' : '') . '" href="' . e($p['path']) . '"' . ($on ? ' aria-current="page"' : '') . '>'
        . '<i class="bi ' . e($p['icon']) . '" aria-hidden="true"></i><span>' . e($p['label']) . '</span></a>';
};
?>
<aside class="app-sidebar" id="appSidebar">
  <a class="brand" href="/dashboard">
    <span class="brand-hi" lang="hi">जम्मू केंद्रीय विश्वविद्यालय</span>
    <span class="brand-en">CUJ Examinations</span>
  </a>
  <nav aria-label="Main menu">
    <?php if ($user['role'] !== 'EXAM_CELL'): // a coordinator has five pages: one flat list ?>
      <?php foreach ($menu as $key => $p): ?><?= $link($key, $p) ?><?php endforeach; ?>
    <?php else: ?>
      <?= $link('home', $menu['home']) ?>
      <?php foreach (Pages::SECTIONS as $slug => $section): ?>
      <details class="nav-section" name="menu" <?= $page['section'] === $slug ? 'open' : '' ?>>
        <summary><i class="bi <?= e($section['icon']) ?>" aria-hidden="true"></i><span><?= e($section['label']) ?></span><i class="bi bi-chevron-down nav-caret" aria-hidden="true"></i></summary>
        <div class="nav-sub">
          <?php foreach ($menu as $key => $p): if (($p['section'] ?? null) !== $slug) continue; ?><?= $link($key, $p) ?><?php endforeach; ?>
        </div>
      </details>
      <?php endforeach; ?>
      <?= $link('setup', $menu['setup']) ?>
    <?php endif; ?>
  </nav>
</aside>
<div class="sidebar-backdrop d-none" id="sidebarBackdrop"></div>

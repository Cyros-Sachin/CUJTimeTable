<?php
/** @var array $page */
/** @var array $user */
?>
<header class="app-topbar">
  <button class="btn btn-link menu-toggle" id="sidebarToggle" type="button" aria-label="Open menu" aria-controls="appSidebar">
    <i class="bi bi-list"></i>
  </button>
  <?php if ($page['cycle']): ?>
  <div class="exam-picker">
    <label for="cycleSelect">Exam</label>
    <select class="form-select" id="cycleSelect"></select>
  </div>
  <?php endif; ?>
  <div class="dropdown ms-auto">
    <button class="btn user-button dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
      <i class="bi bi-person-circle" aria-hidden="true"></i>
      <span class="user-text"><span class="user-name"><?= e($user['name']) ?></span><span class="user-dept"><?= e($user['department_name'] ?? 'Exam Cell') ?></span></span>
    </button>
    <ul class="dropdown-menu dropdown-menu-end">
      <li><a class="dropdown-item" href="/change-password"><i class="bi bi-key me-2"></i>Change password</a></li>
      <li><a class="dropdown-item" href="/logout"><i class="bi bi-box-arrow-right me-2"></i>Log out</a></li>
    </ul>
  </div>
</header>
<script>
  (() => {
    const bar = document.getElementById('appSidebar');
    const shade = document.getElementById('sidebarBackdrop');
    const set = (open) => { bar.classList.toggle('open', open); shade.classList.toggle('d-none', !open); };
    document.getElementById('sidebarToggle').addEventListener('click', () => set(true));
    shade.addEventListener('click', () => set(false));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') set(false); });
  })();
</script>

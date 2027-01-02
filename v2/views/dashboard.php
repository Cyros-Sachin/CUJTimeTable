<?php /** @var array $user */ ?>
<div class="home-head">
  <h1><?= $user['role'] === 'EXAM_CELL' ? 'Exam progress' : 'Your department’s date sheet' ?></h1>
  <p id="homeLead"><?= $user['role'] === 'EXAM_CELL' ? 'Work down the list. The highlighted step is the one to do next.' : 'Add your papers, check them, then print the date sheet.' ?></p>
</div>
<div id="lockBanner"></div>
<div class="home-grid">
  <div>
    <dl class="facts" id="statCards"></dl>
    <div class="card-surface" id="stepsWrap"><div class="skeleton m-3" style="height:420px"></div></div>
  </div>
  <?php if ($user['role'] === 'EXAM_CELL'): ?>
  <aside>
    <h2 class="h6 fw-semibold mb-1">Everyday tasks</h2>
    <nav class="quick-links" aria-label="Everyday tasks">
      <a href="/duties"><i class="bi bi-arrow-left-right"></i>Replace someone on duty</a>
      <a href="/duties/leave"><i class="bi bi-calendar-x"></i>Mark staff on leave</a>
      <a href="/duties/attendance"><i class="bi bi-pen"></i>Print today’s attendance sheets</a>
      <a href="/datesheets"><i class="bi bi-pencil"></i>Change a paper’s date or time</a>
      <a href="/admin/sessions-cycles"><i class="bi bi-unlock"></i>Let a department edit after the deadline</a>
      <a href="/admin/users"><i class="bi bi-key"></i>Reset a coordinator’s password</a>
    </nav>
  </aside>
  <?php endif; ?>
</div>
<div class="mt-4" id="deptStatusWrap"></div>

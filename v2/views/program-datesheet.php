<?php
/** @var array $page */
use App\Core\View;
?>
<?= View::renderPartial('partials/print-choice', ['page' => $page]) ?>
<div class="card-surface p-4 mb-4">
  <div class="toolbar mb-0">
    <?= View::renderPartial('partials/exam-type') ?>
    <div class="grow">
      <label class="form-label" for="deptSelect">Department</label>
      <select class="form-select" id="deptSelect"></select>
    </div>
    <div class="grow">
      <label class="form-label" for="programSelect">Programme</label>
      <select class="form-select" id="programSelect"></select>
    </div>
    <div class="end">
      <button type="button" class="btn btn-outline-secondary" id="previewBtn" disabled>Preview</button>
      <a href="#" class="btn btn-primary disabled" id="downloadBtn" aria-disabled="true"><i class="bi bi-download me-1"></i>Download PDF</a>
    </div>
  </div>
  <details class="more">
    <summary>Printing for all departments at once</summary>
    <p class="text-muted mb-0">Choose All departments or All programmes for one combined PDF, with separate pages for each department. The serial number you enter goes on the first department’s sheet, and each following department gets the next number (…/045, …/046, …/047).</p>
  </details>
</div>
<div class="card-surface p-4">
  <h2 class="h6 fw-semibold mb-3">Included in this PDF</h2>
  <div id="summaryList"></div>
</div>
<?= View::renderPartial('partials/pdf-preview') ?>

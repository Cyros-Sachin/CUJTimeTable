<?php
/** @var array $page */
use App\Core\View;
?>
<?= View::renderPartial('partials/print-choice', ['page' => $page]) ?>
<div class="toolbar">
  <?= View::renderPartial('partials/exam-type') ?>
  <div class="grow d-none" id="deptFilterWrap" style="max-width: 420px;">
    <label class="form-label" for="deptFilter">Department</label>
    <select class="form-select" id="deptFilter"></select>
  </div>
</div>
<div class="card-surface p-4 mb-4">
  <h2 class="h6 fw-semibold mb-3">One day</h2>
  <div class="toolbar mb-0">
    <div class="field" style="flex-basis: 340px;">
      <label class="form-label" for="dateWiseSelect">Date</label>
      <select class="form-select" id="dateWiseSelect"></select>
    </div>
    <div class="field">
      <label class="form-label" for="programFilter">Programme</label>
      <select class="form-select" id="programFilter"></select>
    </div>
    <div class="field" style="max-width: 170px;">
      <label class="form-label" for="semesterFilter">Semester</label>
      <select class="form-select" id="semesterFilter"></select>
    </div>
    <div class="end">
      <button type="button" class="btn btn-outline-secondary" id="dateWisePreviewBtn" disabled>Preview</button>
      <a href="#" class="btn btn-primary disabled" id="dateWiseDownloadBtn" aria-disabled="true"><i class="bi bi-download me-1"></i>Download PDF</a>
    </div>
  </div>
</div>
<div class="card-surface p-4">
  <h2 class="h6 fw-semibold mb-3">One semester</h2>
  <div id="groupsList"><div class="skeleton" style="height:160px"></div></div>
</div>
<?= View::renderPartial('partials/pdf-preview') ?>

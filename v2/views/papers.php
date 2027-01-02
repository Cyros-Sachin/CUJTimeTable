<?php use App\Core\View; ?>
<div id="lockBanner" class="d-none" role="status"></div>
<div class="toolbar">
  <?= View::renderPartial('partials/exam-type') ?>
  <div class="field d-none" id="deptFilterWrap">
    <label class="form-label" for="deptFilter">Department</label>
    <select class="form-select" id="deptFilter"></select>
  </div>
  <div class="field">
    <label class="form-label" for="programFilter">Programme</label>
    <select class="form-select" id="programFilter"></select>
  </div>
  <div class="field" style="max-width: 170px;">
    <label class="form-label" for="semesterFilter">Semester</label>
    <select class="form-select" id="semesterFilter"></select>
  </div>
  <div class="end" id="addPaperWrap">
    <a href="/datesheets/upload" class="btn btn-outline-secondary"><i class="bi bi-cloud-upload me-1"></i>Upload from Excel</a>
    <a href="/entries/new" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Add a paper</a>
  </div>
</div>
<div class="card-surface p-3">
  <div class="table-scroll" id="entriesTableWrap"><div class="skeleton" style="height:320px"></div></div>
  <div id="entriesPager"></div>
</div>

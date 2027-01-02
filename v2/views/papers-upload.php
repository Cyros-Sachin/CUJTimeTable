<?php use App\Core\View; ?>
<div id="lockBanner" class="d-none" role="status"></div>
<div class="card-surface p-4" id="uploadCard" style="max-width: 820px;">
  <h2 class="step-title"><span class="step-no">1</span>Choose what you are uploading</h2>
  <div class="toolbar mb-4">
    <?= View::renderPartial('partials/exam-type') ?>
    <div class="grow d-none" id="deptFilterWrap">
      <label class="form-label" for="deptFilter">Department</label>
      <select class="form-select" id="deptFilter"></select>
    </div>
  </div>

  <h2 class="step-title"><span class="step-no">2</span>Fill in the template</h2>
  <p class="text-muted mb-2">Use this file so the columns match. Keep the heading row as it is.</p>
  <p class="mb-4"><a href="#" id="templateLink" class="btn btn-outline-secondary"><i class="bi bi-download me-1"></i>Download template</a></p>

  <h2 class="step-title"><span class="step-no">3</span>Upload the filled file</h2>
  <div class="upload-drop" id="uploadDrop">
    <p class="mb-2">Drop the Excel or CSV file here, or</p>
    <button type="button" class="btn btn-outline-primary" id="browseBtn">Choose file</button>
    <input type="file" id="fileInput" accept=".xlsx,.csv" class="d-none" />
    <p class="fw-semibold mt-2 mb-0" id="fileName"></p>
  </div>
  <div class="d-flex flex-wrap gap-2 mt-3">
    <button type="button" class="btn btn-primary" id="uploadBtn" disabled>Upload papers</button>
    <button type="button" class="btn btn-outline-secondary" id="validateOnlyBtn" disabled>Check for mistakes only</button>
  </div>
  <div id="uploadResult" class="mt-3" aria-live="polite"></div>
</div>

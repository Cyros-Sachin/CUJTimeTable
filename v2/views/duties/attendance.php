<div class="card-surface p-4" style="max-width: 900px;">
  <div class="row g-3">
    <div class="col-12 col-md-4">
      <label class="form-label" for="attDate">Day</label>
      <select class="form-select" id="attDate"><option value="">All days</option></select>
    </div>
    <div class="col-12 col-md-4">
      <label class="form-label" for="attSlot">Session</label>
      <select class="form-select" id="attSlot"><option value="">All sessions</option></select>
    </div>
    <div class="col-12 col-md-4">
      <label class="form-label" for="attCentre">Centre</label>
      <select class="form-select" id="attCentre"><option value="">All centres</option></select>
    </div>
  </div>
  <p class="my-3" id="attFilterInfo" aria-live="polite"></p>
  <div class="d-flex flex-wrap gap-2">
    <a href="#" id="attFilterPdf" class="btn btn-primary disabled"><i class="bi bi-file-earmark-pdf me-1"></i>Download PDF</a>
    <a href="#" id="attFilterExcel" class="btn btn-outline-secondary disabled"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Download Excel</a>
  </div>
  <details class="more">
    <summary>What is on the sheet</summary>
    <p class="text-muted mb-0">Rooms, courses with programme and semester, students and invigilators, with space for arrival time and signature, students present and absent, copies issued, supplementary sheets, unused copies returned, UFM cases, signature on relieving and remarks. Reserves and the sign-off of the Deputy Superintendent and Superintendent are included, and re-appear sessions get their own pages.</p>
  </details>
</div>

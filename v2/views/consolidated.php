<div class="toolbar">
  <div class="grow">
    <label class="form-label" for="searchInput">Search</label>
    <input type="search" class="form-control" id="searchInput" placeholder="Course code or name" />
  </div>
  <div class="field">
    <label class="form-label" for="deptFilter">Department</label>
    <select class="form-select" id="deptFilter"><option value="">All</option></select>
  </div>
  <div class="field" style="max-width: 170px;">
    <label class="form-label" for="examTypeFilter">Exam type</label>
    <select class="form-select" id="examTypeFilter"><option value="">All</option><option value="REGULAR">Regular</option><option value="REAPPEAR">Re-appear</option></select>
  </div>
  <div class="end">
    <button type="button" class="btn btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#moreFilters" aria-expanded="false" aria-controls="moreFilters">More filters</button>
    <div class="dropdown">
      <button type="button" class="btn btn-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-download me-1"></i>Download</button>
      <ul class="dropdown-menu dropdown-menu-end">
        <li><a class="dropdown-item" href="#" id="exportExcel">Date sheet (Excel)</a></li>
        <li><a class="dropdown-item" href="#" id="exportZip">All date sheet PDFs (ZIP)</a></li>
        <li><hr class="dropdown-divider" /></li>
        <li><h3 class="dropdown-header">Programmes and semesters (PDF)</h3></li>
        <li><a class="dropdown-item" href="#" id="exportSemAll">Full list</a></li>
        <li><a class="dropdown-item" href="#" id="exportSemOdd">List 1 (Sr. No. 1, 3, 5&hellip;)</a></li>
        <li><a class="dropdown-item" href="#" id="exportSemEven">List 2 (Sr. No. 2, 4, 6&hellip;)</a></li>
      </ul>
    </div>
  </div>
</div>
<div class="collapse" id="moreFilters">
  <div class="toolbar">
    <div class="field">
      <label class="form-label" for="programFilter">Programme</label>
      <select class="form-select" id="programFilter"><option value="">All</option></select>
    </div>
    <div class="field">
      <label class="form-label" for="semesterFilter">Semester</label>
      <select class="form-select" id="semesterFilter"><option value="">All</option></select>
    </div>
    <div class="field">
      <label class="form-label" for="dateFrom">From</label>
      <input type="date" class="form-control" id="dateFrom" />
    </div>
    <div class="field">
      <label class="form-label" for="dateTo">To</label>
      <input type="date" class="form-control" id="dateTo" />
    </div>
  </div>
</div>

<ul class="nav nav-pills mb-3" id="viewTabs" aria-label="Show as">
  <li class="nav-item"><button type="button" class="nav-link active" data-view="list">List</button></li>
  <li class="nav-item"><button type="button" class="nav-link" data-view="calendar">Calendar</button></li>
  <li class="nav-item"><button type="button" class="nav-link" data-view="days">Totals by day</button></li>
</ul>
<div class="card-surface p-3">
  <div class="table-scroll" id="resultWrap"><div class="skeleton" style="height:320px"></div></div>
  <div id="pagination" class="d-flex justify-content-between align-items-center pt-3 text-muted"></div>
</div>

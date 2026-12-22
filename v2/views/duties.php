<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
  <div class="d-flex flex-wrap align-items-center gap-2">
    <select class="form-select" id="cycleSelect" style="min-width: 280px;" aria-label="Exam cycle"></select>
    <span id="rosterStatus"></span>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <button type="button" id="generateBtn" class="btn btn-primary btn-sm"><i class="bi bi-arrow-repeat me-1"></i>Generate rotation</button>
    <button type="button" id="publishBtn" class="btn btn-outline-secondary btn-sm"></button>
    <a href="#" id="exportExcel" class="btn btn-outline-secondary btn-sm"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Excel</a>
    <a href="#" id="chartPdf" class="btn btn-outline-secondary btn-sm"><i class="bi bi-file-earmark-pdf me-1"></i>Duty chart</a>
    <a href="#" id="lettersPdf" class="btn btn-outline-secondary btn-sm"><i class="bi bi-envelope-paper me-1"></i>Duty letters</a>
  </div>
</div>

<div class="row g-3 mb-3" id="statsRow"></div>
<div id="alertWrap"></div>

<ul class="nav nav-tabs duty-tabs mb-3" id="dutyTabs" role="tablist">
  <li class="nav-item" role="presentation"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-chart" type="button" role="tab" data-tab="chart"><i class="bi bi-grid-3x3-gap me-1"></i>Duty chart <span class="tab-badge" id="badge-chart"></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-seating" type="button" role="tab" data-tab="seating"><i class="bi bi-door-open me-1"></i>Seating <span class="tab-badge" id="badge-seating"></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-seatplan" type="button" role="tab" data-tab="seatplan"><i class="bi bi-person-lines-fill me-1"></i>Seating plan</button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-reappear" type="button" role="tab" data-tab="reappear"><i class="bi bi-arrow-repeat me-1"></i>Re-appear <span class="tab-badge" id="badge-reappear"></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-load" type="button" role="tab" data-tab="load"><i class="bi bi-people me-1"></i>Staff &amp; letters</button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-roles" type="button" role="tab" data-tab="roles"><i class="bi bi-person-badge me-1"></i>Superintendents <span class="tab-badge" id="badge-roles"></span></button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-settings" type="button" role="tab" data-tab="settings"><i class="bi bi-sliders me-1"></i>Settings &amp; leave</button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-attendance" type="button" role="tab" data-tab="attendance"><i class="bi bi-pen me-1"></i>Attendance sheet</button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-attfilter" type="button" role="tab" data-tab="attfilter"><i class="bi bi-funnel me-1"></i>Attendance by day / centre</button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-csummary" type="button" role="tab" data-tab="csummary"><i class="bi bi-clipboard-data me-1"></i>Supdt. &amp; deputy summary</button></li>
  <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-remuneration" type="button" role="tab" data-tab="remuneration"><i class="bi bi-cash-coin me-1"></i>Remuneration</button></li>
</ul>

<div class="tab-content">
  <div class="tab-pane fade show active" id="tab-chart" role="tabpanel">
    <div class="card-surface p-3">
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
        <h3 class="h6 fw-semibold mb-0">Duty chart</h3>
        <div class="d-flex flex-wrap align-items-center gap-2">
          <a href="#" id="seatingTemplate" class="btn btn-outline-secondary btn-sm"><i class="bi bi-download me-1"></i>Seating template</a>
          <button type="button" id="seatingUploadBtn" class="btn btn-outline-primary btn-sm"><i class="bi bi-cloud-upload me-1"></i>Upload seating</button>
          <input type="file" id="seatingFile" accept=".xlsx" class="d-none" />
          <input type="search" class="form-control form-control-sm" id="slotSearch" placeholder="Find staff by name or code…" style="max-width: 240px;" />
        </div>
      </div>
      <div id="seatingResult"></div>
      <div id="slotsWrap"><div class="skeleton" style="height:320px"></div></div>
    </div>
  </div>

  <div class="tab-pane fade" id="tab-seating" role="tabpanel">
    <div class="row g-3">
      <div class="col-12 col-xl-5">
        <div class="card-surface p-3 h-100" id="cycleRoomsWrap"><div class="skeleton" style="height:240px"></div></div>
      </div>
      <div class="col-12 col-xl-7">
        <div class="card-surface p-3 h-100" id="autoSeatWrap"></div>
      </div>
    </div>
  </div>

  <div class="tab-pane fade" id="tab-seatplan" role="tabpanel">
    <div class="row g-3">
      <div class="col-12 col-xl-7"><div class="card-surface p-3 h-100" id="seatPlanWrap"></div></div>
      <div class="col-12 col-xl-5"><div class="card-surface p-3 h-100" id="rollsWrap"><div class="skeleton" style="height:200px"></div></div></div>
    </div>
  </div>

  <div class="tab-pane fade" id="tab-reappear" role="tabpanel">
    <div class="card-surface p-3" id="reappearWrap"></div>
  </div>

  <div class="tab-pane fade" id="tab-load" role="tabpanel">
    <div class="card-surface p-3" id="loadWrap"></div>
  </div>

  <div class="tab-pane fade" id="tab-roles" role="tabpanel">
    <div class="card-surface p-3" id="rolesWrap"></div>
  </div>

  <div class="tab-pane fade" id="tab-settings" role="tabpanel">
    <div class="row g-3">
      <div class="col-12 col-lg-6">
        <form class="card-surface p-3 h-100" id="settingsForm" novalidate>
          <h3 class="h6 fw-semibold mb-1">Rotation settings</h3>
          <p class="small text-muted mb-3">Sessions with a seating allotment get teachers room by room. Sessions without seating use the estimate below (students &divide; ratio, at least the minimum).</p>
          <div class="row g-2">
            <div class="col-4">
              <label class="form-label small" for="set_threshold">Room size limit</label>
              <input type="number" min="1" max="1000" class="form-control form-control-sm" id="set_threshold" name="room_threshold" />
              <div class="invalid-text" data-error-for="room_threshold"></div>
            </div>
            <div class="col-4">
              <label class="form-label small" for="set_small">Teachers up to limit</label>
              <input type="number" min="1" max="10" class="form-control form-control-sm" id="set_small" name="per_room_small" />
              <div class="invalid-text" data-error-for="per_room_small"></div>
            </div>
            <div class="col-4">
              <label class="form-label small" for="set_large">Teachers above limit</label>
              <input type="number" min="1" max="10" class="form-control form-control-sm" id="set_large" name="per_room_large" />
              <div class="invalid-text" data-error-for="per_room_large"></div>
            </div>
            <div class="col-12"><hr class="my-1" /></div>
            <div class="col-6">
              <label class="form-label small" for="set_spi">Students per invigilator (no seating)</label>
              <input type="number" min="1" max="1000" class="form-control form-control-sm" id="set_spi" name="students_per_invigilator" />
              <div class="invalid-text" data-error-for="students_per_invigilator"></div>
            </div>
            <div class="col-6">
              <label class="form-label small" for="set_min">Minimum per session (no seating)</label>
              <input type="number" min="0" max="500" class="form-control form-control-sm" id="set_min" name="min_per_slot" />
              <div class="invalid-text" data-error-for="min_per_slot"></div>
            </div>
            <div class="col-6">
              <label class="form-label small" for="set_reserve">Reserves per session without seating <span class="text-muted">(with seating: 1 room 0, 2&ndash;4 rooms 1, more 2)</span></label>
              <input type="number" min="0" max="100" class="form-control form-control-sm" id="set_reserve" name="reserve_per_slot" />
              <div class="invalid-text" data-error-for="reserve_per_slot"></div>
            </div>
            <div class="col-6">
              <label class="form-label small" for="set_reserve_limit">Reserve duties per person, whole exam <span class="text-muted">(0 = no limit)</span></label>
              <input type="number" min="0" max="100" class="form-control form-control-sm" id="set_reserve_limit" name="max_reserve_per_person" />
              <div class="invalid-text" data-error-for="max_reserve_per_person"></div>
            </div>
            <div class="col-6">
              <label class="form-label small" for="set_reappear_centre">Re-appear exams held at (centre)</label>
              <input type="text" maxlength="60" class="form-control form-control-sm" id="set_reappear_centre" name="reappear_centre" placeholder="e.g. PMMMNMTT" />
              <div class="invalid-text" data-error-for="reappear_centre"></div>
            </div>
            <div class="col-6">
              <label class="form-label small" for="set_day">Max duties per day</label>
              <input type="number" min="1" max="10" class="form-control form-control-sm" id="set_day" name="max_per_day" />
              <div class="invalid-text" data-error-for="max_per_day"></div>
            </div>
            <div class="col-12"><hr class="my-1" /><div class="small fw-semibold">Max duties per cycle by designation <span class="text-muted fw-normal">(0 = no limit; other designations have no limit)</span></div></div>
            <div class="col-4">
              <label class="form-label small" for="set_cap_asst">Assistant Professor</label>
              <input type="number" min="0" max="100" class="form-control form-control-sm" id="set_cap_asst" name="max_duties_asst" />
              <div class="invalid-text" data-error-for="max_duties_asst"></div>
            </div>
            <div class="col-4">
              <label class="form-label small" for="set_cap_assoc">Associate Professor</label>
              <input type="number" min="0" max="100" class="form-control form-control-sm" id="set_cap_assoc" name="max_duties_assoc" />
              <div class="invalid-text" data-error-for="max_duties_assoc"></div>
            </div>
            <div class="col-4">
              <label class="form-label small" for="set_cap_prof">Professor</label>
              <input type="number" min="0" max="100" class="form-control form-control-sm" id="set_cap_prof" name="max_duties_prof" />
              <div class="invalid-text" data-error-for="max_duties_prof"></div>
            </div>
            <div class="col-12">
              <div class="form-check">
                <input type="checkbox" class="form-check-input" id="set_auto_raise" name="auto_raise_caps" />
                <label class="form-check-label small" for="set_auto_raise">When staff run out and rooms still need invigilators, raise the limits automatically: Assistant Professor first, then Associate Professor, then Professor (one duty at a time)</label>
              </div>
              <div class="small text-muted mt-1" id="raisedCapsNote"></div>
            </div>
            <div class="col-12">
              <div class="form-check">
                <input type="checkbox" class="form-check-input" id="set_reserve_desig" name="reserve_asst_assoc_only" />
                <label class="form-check-label small" for="set_reserve_desig">Reserves only from Assistant and Associate Professors (no Professors as reserves)</label>
              </div>
            </div>
            <div class="col-12">
              <div class="form-check">
                <input type="checkbox" class="form-check-input" id="set_own" name="exclude_own_department" />
                <label class="form-check-label small" for="set_own">Don't assign staff to a slot where their own department has a paper</label>
              </div>
            </div>
            <div class="col-12">
              <hr class="my-1" />
              <div class="d-flex justify-content-between align-items-baseline">
                <div class="small fw-semibold">Departments in the rotation <span class="text-muted fw-normal">(optional)</span></div>
                <button type="button" class="btn btn-link btn-sm p-0" id="rotDeptClear">Clear (all departments)</button>
              </div>
              <div class="small text-muted mb-1" id="rotDeptSummary"></div>
              <div class="border rounded p-2" id="rotDeptList" style="max-height: 180px; overflow-y: auto;"></div>
              <div class="invalid-text" data-error-for="rotation_departments"></div>
            </div>
          </div>
          <div class="d-flex justify-content-end mt-3">
            <button type="submit" class="btn btn-outline-primary btn-sm" id="saveSettingsBtn">Save settings</button>
          </div>
        </form>
      </div>
      <div class="col-12 col-lg-6">
        <div class="card-surface p-3 h-100" id="unavailWrap"></div>
      </div>
    </div>
  </div>

  <div class="tab-pane fade" id="tab-attendance" role="tabpanel">
    <div class="card-surface p-3" id="attendanceWrap">
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
        <div>
          <h3 class="h6 fw-semibold mb-1"><i class="bi bi-pen me-1"></i>Invigilator attendance sheet</h3>
          <div class="small text-muted">One page per centre per session (and per re-appear session): rooms, courses with programme and semester, students and invigilators,
            with space for arrival time and signature, students present / absent, copies issued, supplementary sheets, unused copies returned,
            UFM cases, signature on relieving and remarks. Reserves and the Deputy Superintendent / Superintendent sign-off are included.</div>
        </div>
        <div class="d-flex flex-wrap gap-2">
          <a href="#" id="attendancePdf" class="btn btn-outline-primary btn-sm"><i class="bi bi-file-earmark-pdf me-1"></i>Attendance sheet (PDF)</a>
          <a href="#" id="attendanceExcel" class="btn btn-outline-success btn-sm"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Attendance sheet (Excel)</a>
        </div>
      </div>
    </div>
  </div>

  <div class="tab-pane fade" id="tab-attfilter" role="tabpanel">
    <div class="card-surface p-3">
      <h3 class="h6 fw-semibold mb-1"><i class="bi bi-funnel me-1"></i>Attendance sheet for a day, session or centre</h3>
      <div class="small text-muted mb-3">All choices are optional: leave one on "All" to include everything for it.</div>
      <div class="row g-3 align-items-end">
        <div class="col-12 col-md-3">
          <label class="form-label" for="attDate">Day</label>
          <select class="form-select" id="attDate"><option value="">All days</option></select>
        </div>
        <div class="col-12 col-md-3">
          <label class="form-label" for="attSlot">Session</label>
          <select class="form-select" id="attSlot"><option value="">All sessions</option></select>
        </div>
        <div class="col-12 col-md-3">
          <label class="form-label" for="attCentre">Centre</label>
          <select class="form-select" id="attCentre"><option value="">All centres</option></select>
        </div>
        <div class="col-12 col-md-3 d-flex flex-wrap gap-2">
          <a href="#" id="attFilterPdf" class="btn btn-outline-primary btn-sm"><i class="bi bi-file-earmark-pdf me-1"></i>PDF</a>
          <a href="#" id="attFilterExcel" class="btn btn-outline-success btn-sm"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Excel</a>
        </div>
      </div>
      <div class="small text-muted mt-3" id="attFilterInfo"></div>
    </div>
  </div>

  <div class="tab-pane fade" id="tab-remuneration" role="tabpanel">
    <div class="card-surface p-3" id="remWrap"></div>
  </div>

  <div class="tab-pane fade" id="tab-csummary" role="tabpanel">
    <div class="card-surface p-3">
      <div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-3">
        <div>
          <h3 class="h6 fw-semibold mb-1"><i class="bi bi-clipboard-data me-1"></i>Centre summary for the Superintendent and Deputy Superintendents</h3>
          <div class="small text-muted">Date-wise, per session: rooms, papers, students, invigilators and reserves. The Superintendent's copy covers every centre;
            each Deputy's copy covers only their own centre, with a column to sign.</div>
        </div>
        <div style="min-width: 220px;">
          <label class="form-label small mb-1" for="csDate">Day (optional)</label>
          <select class="form-select form-select-sm" id="csDate"><option value="">All days</option></select>
        </div>
      </div>
      <div id="csWrap"></div>
    </div>
  </div>
</div>

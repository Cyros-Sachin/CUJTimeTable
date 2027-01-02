import { apiGet, apiSend, apiUpload, ApiError, buildQuery } from './api.js';
import { toast, confirmDialog, ddmmyyyy, weekdayOf, el } from './ui.js';
import { bindPdfDownload } from './pdf-options.js';
import { setupCyclePicker } from './cycle.js';

// Used by three pages: All papers, Upload from Excel, and Print (one semester / one day).
// Each part runs only when its elements are on the page.
const $ = (id) => document.getElementById(id);

let meta = null;
let user = null;
let selectedFile = null;

const qs = new URLSearchParams(location.search);
const state = {
  cycle_id: null,
  exam_type: qs.get('exam_type') || 'REGULAR',
  department_id: qs.get('department_id') ? Number(qs.get('department_id')) : null,
  program_id: qs.get('program_id') ? Number(qs.get('program_id')) : null,
  semester: qs.get('semester') ? Number(qs.get('semester')) : null,
};
let page = 1;


function pushState() {
  const params = buildQuery(state);
  page = 1;
  history.replaceState(null, '', location.pathname + params);
}

function fillSelect(selectEl, options, placeholder) {
  selectEl.innerHTML = '';
  selectEl.appendChild(el('option', { value: '' }, placeholder));
  options.forEach((opt) => selectEl.appendChild(el('option', { value: String(opt.value) }, opt.label)));
}

async function init() {
  user = (await apiGet('/auth/me')).data;
  meta = (await apiGet('/meta')).data;

  if (user.role === 'DEPT_COORDINATOR') {
    state.department_id = user.department.id;
  } else {
    document.getElementById('deptFilterWrap').classList.remove('d-none');
    fillSelect(document.getElementById('deptFilter'), meta.departments.map((d) => ({ value: d.id, label: d.name })), 'All departments');
    if (state.department_id) document.getElementById('deptFilter').value = String(state.department_id);
  }

  state.cycle_id = setupCyclePicker(meta.cycles, (id) => {
    state.cycle_id = id;
    pushState();
    refreshAll();
  });

  document.querySelectorAll('#examTypeTabs .nav-link').forEach((btn) => {
    btn.classList.toggle('active', btn.dataset.examType === state.exam_type);
    btn.addEventListener('click', () => {
      document.querySelectorAll('#examTypeTabs .nav-link').forEach((b) => b.classList.remove('active'));
      btn.classList.add('active');
      state.exam_type = btn.dataset.examType;
      pushState();
      refreshAll();
    });
  });

  refreshProgramFilterOptions();
  document.getElementById('deptFilter')?.addEventListener('change', (e) => {
    state.department_id = Number(e.target.value) || null;
    state.program_id = null;
    refreshProgramFilterOptions();
    pushState();
    refreshAll();
  });
  $('programFilter')?.addEventListener('change', (e) => {
    state.program_id = Number(e.target.value) || null;
    pushState();
    refreshAll();
  });

  if ($('semesterFilter')) fillSelect($('semesterFilter'), Array.from({ length: 12 }, (_, i) => ({ value: i + 1, label: String(i + 1) })), 'All semesters');
  if (state.semester && $('semesterFilter')) $('semesterFilter').value = String(state.semester);
  $('semesterFilter')?.addEventListener('change', (e) => {
    state.semester = Number(e.target.value) || null;
    pushState();
    refreshAll();
  });

  if ($('uploadCard')) setupUpload();
  if ($('dateWiseSelect')) setupDateWise();
  bindPdfDownload($('pdfDownloadLink'));
  await refreshAll();
}

function refreshProgramFilterOptions() {
  if (!$('programFilter')) return;
  const programs = meta.programs.filter((p) => !state.department_id || p.department_id === state.department_id);
  fillSelect(document.getElementById('programFilter'), programs.map((p) => ({ value: p.id, label: p.name })), 'All programmes');
  if (state.program_id) document.getElementById('programFilter').value = String(state.program_id);
}

function selectedCycle() {
  return meta.cycles.find((c) => c.id === state.cycle_id) || null;
}

/** Coordinators lose add/edit/delete/upload once the cycle's deadline has passed (unless re-opened). */
function canEditSelectedCycle() {
  const cycle = selectedCycle();
  return !cycle || cycle.can_edit !== false;
}

function renderLockState() {
  const banner = document.getElementById('lockBanner');
  const cycle = selectedCycle();
  const editable = canEditSelectedCycle();
  if (!banner) return;
  [$('uploadCard'), $('addPaperWrap')].forEach((n) => n && n.classList.toggle('d-none', !editable));
  banner.className = 'd-none';
  banner.innerHTML = '';
  if (!cycle) return;

  let icon = null;
  let text = null;
  let tone = 'notice warn';
  if (cycle.lock_reason === 'CYCLE_LOCKED') {
    icon = 'bi-lock-fill';
    text = 'The Exam Cell has locked this exam. Papers can be viewed but not changed.';
    tone = 'notice warn';
  } else if (cycle.lock_reason === 'DEADLINE_PASSED') {
    icon = 'bi-lock-fill';
    text = `The submission deadline (${ddmmyyyy(cycle.submission_deadline)}) has passed. Uploads and edits are locked. Contact the Exam Cell if you need to make changes.`;
    tone = 'notice warn';
  } else if (cycle.reopened) {
    icon = 'bi-unlock-fill';
    text = cycle.unlocked_until
      ? `The Exam Cell has re-opened this exam for your department until ${ddmmyyyy(cycle.unlocked_until)}.`
      : 'The Exam Cell has re-opened this exam for your department.';
  } else if (cycle.submission_deadline && user.role === 'DEPT_COORDINATOR') {
    icon = 'bi-calendar-event';
    text = `Submission deadline: ${ddmmyyyy(cycle.submission_deadline)}. After this date, uploads and edits will be locked.`;
    tone = 'notice';
  }
  if (!text) return;
  banner.className = tone;
  banner.append(el('span', {}, [el('i', { class: `bi ${icon} me-2` }), text]));
}

async function refreshAll() {
  renderLockState();
  await Promise.all([
    $('entriesTableWrap') && refreshEntriesTable(),
    $('groupsList') && refreshGroups(),
    $('dateWiseSelect') && refreshDateWiseOptions(),
  ]);
}

async function refreshEntriesTable() {
  const wrap = document.getElementById('entriesTableWrap');
  if (!state.cycle_id) { wrap.innerHTML = '<p class="text-muted mb-0">No exam is open.</p>'; return; }
  wrap.innerHTML = '<div class="skeleton" style="height:200px"></div>';

  const res = await apiGet(`/entries${buildQuery({ cycle_id: state.cycle_id, exam_type: state.exam_type, department_id: state.department_id, program_id: state.program_id, semester: state.semester, page, page_size: PAGE_SIZE })}`);
  const rows = res.data;
  renderPager(res.meta);

  if (!rows.length) {
    wrap.innerHTML = '';
    wrap.appendChild(el('p', { class: 'text-muted mb-0' }, 'No papers here yet.'));
    return;
  }

  const editable = canEditSelectedCycle();
  const table = el('table', { class: 'table align-middle mb-0' }, [
    el('thead', {}, el('tr', {}, ['Date', 'Time', 'Course', 'Programme', 'Type', 'Students', ''].map((h) => el('th', {}, h)))),
    el('tbody', {}, rows.map((r) => el('tr', {}, [
      el('td', {}, [`${ddmmyyyy(r.exam_date)}`, el('br'), el('span', { class: 'text-muted small' }, `(${weekdayOf(r.exam_date)})`)]),
      el('td', {}, r.time_slot_label),
      el('td', {}, [el('div', { class: 'fw-semibold' }, r.course_name), el('div', { class: 'text-muted' }, r.course_code)]),
      el('td', {}, [r.program_name, el('div', { class: 'text-muted' }, `Semester ${r.semester}`)]),
      el('td', {}, r.subject_type_name),
      el('td', {}, String(r.student_count)),
      el('td', { class: 'text-end text-nowrap' }, editable ? [
        el('a', { href: `/entries/${r.id}/edit`, class: 'btn btn-sm btn-link', title: 'Edit', 'aria-label': `Edit ${r.course_code}` }, el('i', { class: 'bi bi-pencil' })),
        el('button', {
          type: 'button', class: 'btn btn-sm btn-link text-danger', title: 'Delete', 'aria-label': `Delete ${r.course_code}`,
          onclick: () => deleteEntry(r.id),
        }, el('i', { class: 'bi bi-trash' })),
      ] : el('i', { class: 'bi bi-lock text-muted', title: 'Locked' })),
    ]))),
  ]);

  wrap.innerHTML = '';
  wrap.appendChild(table);
}

const PAGE_SIZE = 50;
function renderPager(info) {
  const wrap = $('entriesPager');
  wrap.innerHTML = '';
  const pages = Math.max(1, Math.ceil(info.total / info.page_size));
  if (page > pages) { page = pages; refreshEntriesTable(); return; }
  if (!info.total) return;
  const go = (d) => { page += d; refreshEntriesTable(); window.scrollTo({ top: 0 }); };
  const btn = (label, d, off) => el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', disabled: off ? 'disabled' : undefined, onclick: () => go(d) }, label);
  wrap.appendChild(el('div', { class: 'd-flex flex-wrap justify-content-between align-items-center gap-2 pt-3' }, [
    el('span', { class: 'text-muted' }, pages > 1 ? `Page ${page} of ${pages} (${info.total} papers)` : `${info.total} paper${info.total === 1 ? '' : 's'}`),
    pages > 1 ? el('div', { class: 'd-flex gap-2' }, [btn('Previous', -1, page <= 1), btn('Next', 1, page >= pages)]) : '',
  ]));
}

async function deleteEntry(id) {
  const ok = await confirmDialog({ title: 'Delete this paper?', message: 'It will be removed from the date sheet. This cannot be undone.', confirmLabel: 'Delete', danger: true });
  if (!ok) return;
  try {
    await apiSend('DELETE', `/entries/${id}`);
    toast('Paper deleted');
    refreshAll();
  } catch (err) {
    toast(err instanceof ApiError ? err.message : 'Could not delete the paper', 'error');
  }
}

async function refreshGroups() {
  const wrap = document.getElementById('groupsList');
  if (!state.cycle_id) { wrap.innerHTML = ''; return; }
  wrap.innerHTML = '<div class="skeleton" style="height:120px"></div>';

  const res = await apiGet(`/datesheets${buildQuery({ cycle_id: state.cycle_id, exam_type: state.exam_type, department_id: state.department_id })}`);
  const groups = res.data;

  if (!groups.length) {
    wrap.innerHTML = '';
    wrap.appendChild(el('p', { class: 'text-muted mb-0' }, 'No papers for this choice yet.'));
    return;
  }

  wrap.innerHTML = '';
  const list = el('ul', { class: 'list-unstyled d-flex flex-column gap-2 mb-0' },
    groups.map((g) => {
      const downloadLink = el('a', { href: pdfUrl(g, true), class: 'btn btn-outline-secondary btn-sm' }, [el('i', { class: 'bi bi-download me-1' }), 'Download']);
      bindPdfDownload(downloadLink);
      return el('li', { class: 'd-flex flex-wrap align-items-center justify-content-between gap-2 border rounded px-3 py-2' }, [
      el('div', {}, [
        el('div', { class: 'fw-semibold' }, `${g.program_name}, semester ${g.semester} ${g.department_code ? `(${g.department_code})` : ''}`),
        el('div', { class: 'text-muted' }, [
          `${g.course_count} papers · ${ddmmyyyy(g.first_date)} – ${ddmmyyyy(g.last_date)}`,
        ]),
      ]),
      el('div', { class: 'd-flex gap-2' }, [
        el('button', { type: 'button', class: 'btn btn-outline-secondary btn-sm', onclick: () => previewPdf(g) }, [el('i', { class: 'bi bi-eye me-1' }), 'Preview']),
        downloadLink,
      ]),
    ]);
    }));
  wrap.appendChild(list);
}

function pdfUrl(g, download) {
  return `/api/datesheets/pdf${buildQuery({ cycle_id: state.cycle_id, program_id: g.program_id, semester: g.semester, exam_type: state.exam_type, download: download ? 1 : undefined })}`;
}

function previewPdf(g) {
  document.getElementById('pdfPreviewTitle').textContent = `${g.program_name}, semester ${g.semester}`;
  document.getElementById('pdfPreviewFrame').src = pdfUrl(g, false);
  document.getElementById('pdfDownloadLink').href = pdfUrl(g, true);
  bootstrap.Modal.getOrCreateInstance(document.getElementById('pdfPreviewModal')).show();
}

/** Filters the date-wise endpoints share with the rest of the page. */
function dateWiseFilters() {
  return { cycle_id: state.cycle_id, exam_type: state.exam_type, department_id: state.department_id, program_id: state.program_id, semester: state.semester };
}

function dateWisePdfUrl(date, download) {
  return `/api/datesheets/date-pdf${buildQuery({ ...dateWiseFilters(), date, download: download ? 1 : undefined })}`;
}

function updateDateWiseButtons() {
  const date = document.getElementById('dateWiseSelect').value;
  const link = document.getElementById('dateWiseDownloadBtn');
  document.getElementById('dateWisePreviewBtn').disabled = !date;
  link.classList.toggle('disabled', !date);
  link.setAttribute('aria-disabled', date ? 'false' : 'true');
  link.href = date ? dateWisePdfUrl(date, true) : '#';
}

function setupDateWise() {
  document.getElementById('dateWiseSelect').addEventListener('change', updateDateWiseButtons);
  bindPdfDownload(document.getElementById('dateWiseDownloadBtn'));
  document.getElementById('dateWisePreviewBtn').addEventListener('click', () => {
    const date = document.getElementById('dateWiseSelect').value;
    if (!date) return;
    document.getElementById('pdfPreviewTitle').textContent = `Date sheet — ${ddmmyyyy(date)} (${weekdayOf(date)})`;
    document.getElementById('pdfPreviewFrame').src = dateWisePdfUrl(date, false);
    document.getElementById('pdfDownloadLink').href = dateWisePdfUrl(date, true);
    bootstrap.Modal.getOrCreateInstance(document.getElementById('pdfPreviewModal')).show();
  });
}

async function refreshDateWiseOptions() {
  const select = document.getElementById('dateWiseSelect');
  const previous = select.value;
  if (!state.cycle_id) {
    fillSelect(select, [], 'Select a date…');
    updateDateWiseButtons();
    return;
  }
  const res = await apiGet(`/datesheets/dates${buildQuery(dateWiseFilters())}`);
  fillSelect(select, res.data.map((d) => ({
    value: d.exam_date, label: `${ddmmyyyy(d.exam_date)} (${weekdayOf(d.exam_date)}) — ${d.exam_count} exam(s)`,
  })), res.data.length ? 'Select a date…' : 'No exams for these filters');
  if (previous && res.data.some((d) => d.exam_date === previous)) select.value = previous;
  updateDateWiseButtons();
}

function setupUpload() {
  document.getElementById('templateLink').addEventListener('click', (e) => {
    e.preventDefault();
    window.location.href = `/api/entries/template${buildQuery({ exam_type: state.exam_type, exam_cycle_id: state.cycle_id, department_id: user.role === 'EXAM_CELL' ? state.department_id : undefined, program_id: state.program_id })}`;
  });

  const drop = document.getElementById('uploadDrop');
  const input = document.getElementById('fileInput');
  document.getElementById('browseBtn').addEventListener('click', () => input.click());
  input.addEventListener('change', () => setFile(input.files[0]));

  drop.addEventListener('dragover', (e) => { e.preventDefault(); drop.classList.add('drag-over'); });
  drop.addEventListener('dragleave', () => drop.classList.remove('drag-over'));
  drop.addEventListener('drop', (e) => {
    e.preventDefault();
    drop.classList.remove('drag-over');
    setFile(e.dataTransfer.files[0]);
  });

  document.getElementById('validateOnlyBtn').addEventListener('click', () => runUpload(true));
  document.getElementById('uploadBtn').addEventListener('click', () => runUpload(false));
}

function setFile(file) {
  selectedFile = file || null;
  document.getElementById('fileName').textContent = selectedFile ? selectedFile.name : '';
  document.getElementById('validateOnlyBtn').disabled = !selectedFile;
  document.getElementById('uploadBtn').disabled = !selectedFile;
}

async function runUpload(dryRun) {
  if (!selectedFile || !state.cycle_id) {
    toast('Choose a file first', 'error');
    return;
  }
  const resultBox = document.getElementById('uploadResult');
  resultBox.innerHTML = '';

  const fd = new FormData();
  fd.append('file', selectedFile);
  fd.append('exam_cycle_id', String(state.cycle_id));
  fd.append('exam_type', state.exam_type);
  fd.append('dry_run', dryRun ? 'true' : 'false');
  if (user.role === 'EXAM_CELL' && state.department_id) fd.append('department_id', String(state.department_id));

  try {
    const res = await apiUpload('/entries/bulk-upload', fd);
    if (dryRun) {
      toast(`No mistakes found in ${res.data.valid} rows`);
      resultBox.appendChild(el('p', { class: 'text-success mb-0' }, `No mistakes found. ${res.data.valid} papers are ready to upload.`));
    } else {
      toast(`${res.data.inserted} papers added`);
      resultBox.appendChild(el('p', { class: 'text-success mb-0' }, [`${res.data.inserted} papers added. `, el('a', { href: '/datesheets' }, 'See all papers')]));
      setFile(null);
      document.getElementById('fileInput').value = '';
      refreshAll();
    }
  } catch (err) {
    if (err instanceof ApiError && err.rows && err.rows.length) {
      const table = el('table', { class: 'table table-sm' }, [
        el('thead', { class: 'table-danger' }, el('tr', {}, ['Row', 'Field', 'Message'].map((h) => el('th', {}, h)))),
        el('tbody', {}, err.rows.map((r) => el('tr', {}, [el('td', {}, String(r.row)), el('td', {}, r.field), el('td', {}, r.message)]))),
      ]);
      resultBox.appendChild(el('p', { class: 'text-danger fw-semibold mb-2' }, `Nothing was uploaded. Correct these ${err.rows.length} row(s) in the file and upload it again.`));
      resultBox.appendChild(el('div', { class: 'table-scroll', style: 'max-height:20rem;overflow-y:auto;' }, table));
    } else if (err instanceof ApiError) {
      toast(err.message, 'error');
    }
  }
}

init().catch((err) => {
  console.error(err);
  toast('Could not load the date sheet page. Please refresh.', 'error');
});

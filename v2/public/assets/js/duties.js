// Seating, invigilation duties, letters and reports (Exam Cell). Each job has its own page
// (see App\Core\Pages); they all work on the same duty overview of one exam, so they share this
// script. load() draws only the parts whose element is on the page (PARTS, near the end).

import { apiGet, apiSend, apiUpload, ApiError, buildQuery } from './api.js';
import { toast, confirmDialog, ddmmyyyy, el, clearFieldErrors, fieldErrorsFrom } from './ui.js';
import { downloadPdfWithOptions, todayIso } from './pdf-options.js';
import { setupCyclePicker } from './cycle.js';

let cycleId = null;
let overview = null;
let timeSlots = [];
let staffList = [];

const $ = (id) => document.getElementById(id);
const isPublished = () => overview && overview.roster.status === 'PUBLISHED';
const roleLabel = (role) => (role === 'RESERVE' ? 'Reserve' : 'Invigilator');
/** Gets a duty letter: per-session duties, or Superintendent / Deputy Superintendent for the whole exam. */
const hasLetter = (l) => l.total > 0 || !!l.deputy_centre || !!l.is_superintendent;
const wholeRole = (l) => (l.is_superintendent ? 'Superintendent' : (l.deputy_centre ? `Deputy Supdt. (${l.deputy_centre})` : ''));

function errorMessage(err, fallback) {
  return err instanceof ApiError ? err.message : fallback;
}

/**
 * Run a duty change; on a soft conflict (on leave, daily limit, own department) ask the admin
 * and retry with force. Hard conflicts (already on duty in that slot) just show the error.
 */
async function withConflictConfirm(run, successMessage) {
  try {
    await run(false);
  } catch (err) {
    if (!(err instanceof ApiError) || err.code !== 'DUTY_CONFLICT') {
      toast(errorMessage(err, 'Could not save the change'), 'error');
      return false;
    }
    const warnings = (err.fields && err.fields.warnings) || [err.message];
    const ok = await confirmDialog({
      title: 'Give this duty anyway?',
      message: `${warnings.join('. ')}. Assign anyway?`,
      confirmLabel: 'Assign anyway',
    });
    if (!ok) return false;
    try {
      await run(true);
    } catch (err2) {
      toast(errorMessage(err2, 'Could not save the change'), 'error');
      return false;
    }
  }
  toast(successMessage);
  await load();
  return true;
}

// ---- Generic searchable picker modal --------------------------------------------------

let pickerEl = null;
function pick({ title, items, emptyText = 'Nothing to choose from.' }) {
  if (!pickerEl) {
    pickerEl = el('div', { class: 'modal fade', tabindex: '-1' }, el('div', { class: 'modal-dialog modal-dialog-scrollable modal-lg' }, el('div', { class: 'modal-content' }, [
      el('div', { class: 'modal-header' }, [
        el('h5', { class: 'modal-title', 'data-role': 'title' }),
        el('button', { type: 'button', class: 'btn-close', 'data-bs-dismiss': 'modal', 'aria-label': 'Close' }),
      ]),
      el('div', { class: 'modal-body' }, [
        el('input', { type: 'search', class: 'form-control mb-3', 'data-role': 'search', placeholder: 'Search by name, code or department…' }),
        el('div', { class: 'list-group', 'data-role': 'list' }),
      ]),
    ])));
    document.body.appendChild(pickerEl);
  }
  pickerEl.querySelector('[data-role="title"]').textContent = title;
  const search = pickerEl.querySelector('[data-role="search"]');
  const list = pickerEl.querySelector('[data-role="list"]');
  search.value = '';
  const modal = bootstrap.Modal.getOrCreateInstance(pickerEl);

  return new Promise((resolve) => {
    let chosen = null;
    const render = () => {
      const q = search.value.trim().toLowerCase();
      const shown = items.filter((it) => !q || it.search.includes(q)).slice(0, 200);
      list.innerHTML = '';
      if (!shown.length) {
        list.appendChild(el('p', { class: 'text-muted small mb-0' }, emptyText));
        return;
      }
      shown.forEach((it) => {
        const btn = el('button', {
          type: 'button',
          class: `list-group-item list-group-item-action d-flex justify-content-between align-items-start gap-2${it.disabled ? ' disabled' : ''}`,
          onclick: () => { chosen = it.value; modal.hide(); },
        }, [
          el('div', {}, [el('div', { class: 'fw-semibold' }, it.label), it.sub ? el('div', { class: 'small text-muted' }, it.sub) : '']),
          el('div', { class: 'd-flex flex-wrap gap-1 justify-content-end' }, (it.badges || []).map((b) => el('span', { class: `chip ${b.cls}` }, b.text))),
        ]);
        if (it.disabled) btn.setAttribute('disabled', 'disabled');
        list.appendChild(btn);
      });
    };
    const onInput = () => render();
    const onShown = () => search.focus();
    const onHidden = () => {
      search.removeEventListener('input', onInput);
      pickerEl.removeEventListener('shown.bs.modal', onShown);
      pickerEl.removeEventListener('hidden.bs.modal', onHidden);
      resolve(chosen);
    };
    search.addEventListener('input', onInput);
    pickerEl.addEventListener('shown.bs.modal', onShown);
    pickerEl.addEventListener('hidden.bs.modal', onHidden);
    render();
    modal.show();
  });
}

async function pickStaffForSlot(slot, title, role = 'INVIGILATOR') {
  const res = await apiGet(`/duties/candidates${buildQuery({ cycle_id: cycleId, exam_date: slot.exam_date, time_slot_id: slot.time_slot_id, reappear: slot.reappear ? 1 : '' })}`);
  const items = res.data.map((c) => ({
    value: c.staff_id,
    label: `${c.name} (${c.employee_code})`,
    sub: [c.designation, c.department_name].filter(Boolean).join(' · '),
    search: `${c.name} ${c.employee_code} ${c.department_name || ''}`.toLowerCase(),
    disabled: c.blocked,
    badges: [
      { text: `${c.duties} dut${c.duties === 1 ? 'y' : 'ies'}`, cls: 'chip-neutral' },
      ...c.flags.map((f) => ({ text: f, cls: 'chip-reappear' })),
      ...(role === 'RESERVE' && c.can_reserve === false ? [{ text: 'Not for reserve (Asst./Assoc. only)', cls: 'chip-reappear' }] : []),
      ...(role === 'RESERVE' && c.reserve_limit_reached ? [{ text: `Already ${c.reserve_duties} reserve duty`, cls: 'chip-reappear' }] : []),
    ],
  }));
  return pick({ title, items, emptyText: 'No active staff. Add them in Setup > Duty staff.' });
}

// ---- Actions ----------------------------------------------------------------------------

async function addToSlot(slot, role, room = null, centre = null) {
  const where = slot.reappear ? ' · Re-appear' : (room ? ` · ${room.room}` : (centre ? ` · ${centre}` : ''));
  const staffId = await pickStaffForSlot(slot, `Add ${roleLabel(role).toLowerCase()} · ${ddmmyyyy(slot.exam_date)} ${slot.time_slot_label}${where}`, role);
  if (!staffId) return;
  await withConflictConfirm(
    (force) => apiSend('POST', '/duties/assignments', {
      cycle_id: cycleId, exam_date: slot.exam_date, time_slot_id: slot.time_slot_id, staff_id: staffId, role, room_id: room ? room.id : null, centre, force,
      reappear: slot.reappear ? 1 : 0,
    }),
    'Duty added',
  );
}

// ---- Seating allotment ------------------------------------------------------------------

let seatingModalEl = null;
function seatingRow(room = '', students = '', courses = '', centre = '') {
  return el('tr', {}, [
    el('td', {}, el('input', { type: 'text', class: 'form-control form-control-sm', 'data-f': 'room', maxlength: '60', value: room, placeholder: 'e.g. DDE Room No. 02' })),
    el('td', { style: 'width: 8.5rem' }, el('input', { type: 'text', class: 'form-control form-control-sm', 'data-f': 'centre', maxlength: '60', value: centre, placeholder: 'auto' })),
    el('td', { style: 'width: 7rem' }, el('input', { type: 'number', class: 'form-control form-control-sm', 'data-f': 'students', min: '1', max: '1000', value: String(students) })),
    el('td', {}, el('input', { type: 'text', class: 'form-control form-control-sm', 'data-f': 'courses', maxlength: '1000', value: courses, placeholder: 'optional, e.g. UCSE0O001T' })),
    el('td', { class: 'small text-muted text-nowrap', 'data-f': 'need' }),
    el('td', { class: 'text-end' }, el('button', { type: 'button', class: 'btn btn-sm btn-link text-danger p-0', title: 'Remove row', 'data-f': 'del' }, el('i', { class: 'bi bi-x-lg' }))),
  ]);
}

/** Type in / edit one session's seating: room / class + students, one row each. */
async function editSeating(slot) {
  if (!seatingModalEl) {
    seatingModalEl = el('div', { class: 'modal fade', tabindex: '-1' }, el('div', { class: 'modal-dialog modal-lg modal-dialog-scrollable' }, el('div', { class: 'modal-content' }, [
      el('div', { class: 'modal-header' }, [el('h5', { class: 'modal-title', 'data-role': 'title' }), el('button', { type: 'button', class: 'btn-close', 'data-bs-dismiss': 'modal' })]),
      el('div', { class: 'modal-body' }, [
        el('p', { class: 'small text-muted', 'data-role': 'hint' }),
        el('table', { class: 'table table-sm align-middle mb-2' }, [
          el('thead', {}, el('tr', {}, ['Room / Class', 'Centre', 'Students', 'Course codes', 'Teachers', ''].map((h) => el('th', {}, h)))),
          el('tbody', { 'data-role': 'rows' }),
        ]),
        el('div', { class: 'd-flex justify-content-between align-items-center' }, [
          el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', 'data-role': 'add' }, [el('i', { class: 'bi bi-plus-lg me-1' }), 'Add room']),
          el('span', { class: 'small', 'data-role': 'total' }),
        ]),
        el('div', { class: 'invalid-text mt-2', 'data-role': 'error' }),
      ]),
      el('div', { class: 'modal-footer' }, [
        el('button', { type: 'button', class: 'btn btn-outline-danger me-auto', 'data-role': 'clear' }, 'Clear seating'),
        el('button', { type: 'button', class: 'btn btn-secondary', 'data-bs-dismiss': 'modal' }, 'Cancel'),
        el('button', { type: 'button', class: 'btn btn-primary', 'data-role': 'save' }, 'Save seating'),
      ]),
    ])));
    document.body.appendChild(seatingModalEl);
  }
  const m = seatingModalEl;
  const q = (role) => m.querySelector(`[data-role="${role}"]`);
  const r = overview.roster;
  const tbody = q('rows');
  q('title').textContent = `Seating · ${ddmmyyyy(slot.exam_date)} (${slot.weekday}) ${slot.time_slot_label}`;
  q('hint').textContent = `${slot.total_students} students registered in this session. Each room gets ${r.per_room_small} teacher(s), or ${r.per_room_large} if it seats more than ${r.room_threshold}. Course codes are optional; the duty letters print them. Centre: blank = first word of the room name; reserves per centre: 1 room → none, 2–4 rooms → 1, more than 4 → 2.`;
  q('error').textContent = '';
  tbody.innerHTML = '';
  (slot.rooms.length ? slot.rooms : [{ room: '', students: '' }]).forEach((x) => tbody.appendChild(seatingRow(x.room, x.students, (x.course_codes || []).join(', '), x.centre || '')));

  const refresh = () => {
    let seated = 0;
    let teachers = 0;
    tbody.querySelectorAll('tr').forEach((tr) => {
      const n = Number(tr.querySelector('[data-f="students"]').value) || 0;
      const need = n ? (n > r.room_threshold ? r.per_room_large : r.per_room_small) : 0;
      seated += n;
      teachers += need;
      tr.querySelector('[data-f="need"]').textContent = n ? String(need) : '';
    });
    const diff = seated - slot.total_students;
    q('total').innerHTML = '';
    q('total').append(
      `${seated} seated · ${teachers} teachers `,
      diff !== 0 && seated ? el('span', { class: 'chip chip-reappear ms-1' }, diff > 0 ? `${diff} more than registered` : `${-diff} fewer than registered`) : '',
    );
  };
  const onInput = () => refresh();
  const onClick = (e) => {
    const del = e.target.closest('[data-f="del"]');
    if (del) { del.closest('tr').remove(); refresh(); }
  };
  const addRow = () => { tbody.appendChild(seatingRow()); tbody.lastChild.querySelector('input').focus(); };

  const save = async (rooms) => {
    q('error').textContent = '';
    try {
      await apiSend('PUT', '/duties/seating', { cycle_id: cycleId, exam_date: slot.exam_date, time_slot_id: slot.time_slot_id, rooms });
      bootstrap.Modal.getOrCreateInstance(m).hide();
      toast(rooms.length ? `Seating saved: ${rooms.length} room(s). Make the duties again to place teachers in these rooms.` : 'Seating cleared');
      await load();
    } catch (err) {
      q('error').textContent = err instanceof ApiError && err.fields ? Object.values(err.fields).join(' · ') : errorMessage(err, 'Could not save the seating');
    }
  };
  const onSave = () => {
    const rooms = [...tbody.querySelectorAll('tr')]
      .map((tr) => ({
        room: tr.querySelector('[data-f="room"]').value.trim(),
        students: Number(tr.querySelector('[data-f="students"]').value),
        courses: tr.querySelector('[data-f="courses"]').value.trim(),
        centre: tr.querySelector('[data-f="centre"]').value.trim(),
      }))
      .filter((x) => x.room || x.students);
    if (!rooms.length) { q('error').textContent = 'Add at least one room, or use Clear seating.'; return; }
    save(rooms);
  };
  const onClear = async () => {
    const ok = await confirmDialog({ title: 'Clear seating', message: 'Remove this session\'s seating? Teachers posted to its rooms stay on duty but lose their room.', confirmLabel: 'Clear', danger: true });
    if (ok) save([]);
  };

  tbody.addEventListener('input', onInput);
  tbody.addEventListener('click', onClick);
  q('add').addEventListener('click', addRow);
  q('save').addEventListener('click', onSave);
  q('clear').addEventListener('click', onClear);
  q('clear').classList.toggle('d-none', !slot.rooms.length);
  m.addEventListener('hidden.bs.modal', () => {
    tbody.removeEventListener('input', onInput);
    tbody.removeEventListener('click', onClick);
    q('add').removeEventListener('click', addRow);
    q('save').removeEventListener('click', onSave);
    q('clear').removeEventListener('click', onClear);
  }, { once: true });
  refresh();
  bootstrap.Modal.getOrCreateInstance(m).show();
}

/** Upload the seating Excel: validate first, show problems / mismatches, then save. */
async function uploadSeating(file) {
  const out = $('seatingResult');
  out.innerHTML = '';
  const send = async (dryRun) => {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('cycle_id', String(cycleId));
    fd.append('dry_run', dryRun ? 'true' : 'false');
    return (await apiUpload('/duties/seating/import', fd)).data;
  };
  try {
    const check = await send(true);
    const lines = [el('div', {}, `${check.rooms} rooms in ${check.slots} session(s), ${check.students} students seated.`)];
    if (check.mismatches.length) {
      lines.push(el('div', { class: 'mt-1' }, 'Seated ≠ registered in:'));
      lines.push(el('ul', { class: 'mb-0 small' }, check.mismatches.map((x) => el('li', {}, `${ddmmyyyy(x.exam_date)} ${x.time_slot_label}: ${x.seated} seated, ${x.registered} registered`))));
    }
    const ok = await confirmDialog({
      title: 'Upload seating',
      message: `${check.rooms} rooms in ${check.slots} session(s). This replaces the seating of those sessions${check.mismatches.length ? ` (${check.mismatches.length} session(s) have a different seated count than registered)` : ''}. Continue?`,
      confirmLabel: 'Upload',
    });
    out.appendChild(el('div', { class: `alert ${check.mismatches.length ? 'alert-warning' : 'alert-info'} py-2 small mb-2` }, lines));
    if (!ok) return;
    const res = await send(false);
    toast(`Seating saved for ${res.slots} session(s). Make the duties again to place teachers in these rooms.`);
    await load();
  } catch (err) {
    if (err instanceof ApiError && err.rows && err.rows.length) {
      out.appendChild(el('div', { class: 'table-scroll', style: 'max-height:14rem;overflow-y:auto;' }, el('table', { class: 'table table-sm mb-2' }, [
        el('thead', { class: 'table-danger' }, el('tr', {}, ['Row', 'Field', 'Message'].map((h) => el('th', {}, h)))),
        el('tbody', {}, err.rows.map((x) => el('tr', {}, [el('td', {}, String(x.row)), el('td', {}, x.field), el('td', {}, x.message)]))),
      ])));
    }
    toast(errorMessage(err, 'Could not upload the seating'), 'error');
  }
}

async function replaceDuty(slot, a) {
  const staffId = await pickStaffForSlot(slot, `Replace ${a.name} · ${ddmmyyyy(slot.exam_date)} ${slot.time_slot_label}`, a.role);
  if (!staffId) return;
  await withConflictConfirm((force) => apiSend('PUT', `/duties/assignments/${a.id}`, { staff_id: staffId, force }), 'Duty reassigned');
}

async function swapDuty(slot, a) {
  const items = [];
  [...overview.slots, ...(overview.reappear || [])].forEach((s) => {
    if (s.exam_date === slot.exam_date && s.time_slot_id === slot.time_slot_id) return;
    [...s.invigilators, ...(s.reserves || [])].forEach((b) => items.push({
      value: b.id,
      label: `${b.name} (${b.employee_code})`,
      sub: `${ddmmyyyy(s.exam_date)} (${s.weekday}) · ${s.time_slot_label} · ${s.reappear ? 'Re-appear' : roleLabel(b.role)}`,
      search: `${b.name} ${b.employee_code} ${b.department_name || ''} ${ddmmyyyy(s.exam_date)}`.toLowerCase(),
      badges: b.department_code ? [{ text: b.department_code, cls: 'chip-neutral' }] : [],
    }));
  });
  const otherId = await pick({ title: `Swap ${a.name}'s duty on ${ddmmyyyy(slot.exam_date)} ${slot.time_slot_label} with…`, items });
  if (!otherId) return;
  await withConflictConfirm((force) => apiSend('POST', '/duties/assignments/swap', { a_id: a.id, b_id: otherId, force }), 'Duties swapped');
}

async function removeDuty(slot, a) {
  const ok = await confirmDialog({
    title: 'Remove duty',
    message: `Remove ${a.name} from ${ddmmyyyy(slot.exam_date)} ${slot.time_slot_label}? The place stays empty until you add someone or make the duties again.`,
    confirmLabel: 'Remove', danger: true,
  });
  if (!ok) return;
  try {
    await apiSend('DELETE', `/duties/assignments/${a.id}`);
    toast('Duty removed');
    await load();
  } catch (err) {
    toast(errorMessage(err, 'Could not remove the duty'), 'error');
  }
}

async function setOverride(slot, value) {
  try {
    await apiSend('PUT', '/duties/slots', { cycle_id: cycleId, exam_date: slot.exam_date, time_slot_id: slot.time_slot_id, required: value });
    toast(value === null ? 'Back to the calculated number' : 'Number of teachers changed');
    await load();
  } catch (err) {
    toast(errorMessage(err, 'Could not update the slot'), 'error');
  }
}

async function generate() {
  const hasDuties = overview && overview.totals.assigned > 0;
  if (hasDuties) {
    const ok = await confirmDialog({
      title: 'Make the duties again?',
      message: 'The automatic duties will be given out afresh. Duties you added, replaced or swapped by hand are kept.',
      confirmLabel: 'Make duties again',
    });
    if (!ok) return;
  }
  const btn = $('generateBtn');
  btn.disabled = true;
  try {
    const res = await apiSend('POST', '/duties/generate', { cycle_id: cycleId });
    const r = res.data;
    toast(`${r.assigned} duties given in ${r.slots} sessions${r.kept_manual ? `. ${r.kept_manual} changed by hand were kept` : ''}`);
    if (r.raised_caps && r.raised_caps.length) {
      toast(`Staff ran out, limits raised: ${r.raised_caps.map((c) => `${c.designation} ${c.from} → ${c.to}`).join(', ')}`, 'warning');
    }
    if (r.shortfall > 0) toast(`${r.shortfall} places are still empty: not enough staff are free. Add staff or raise the limits in Duty rules.`, 'warning');
    await load();
  } catch (err) {
    toast(errorMessage(err, 'Could not make the duties'), 'error');
  } finally {
    btn.disabled = false;
  }
}

async function togglePublish() {
  const publish = !isPublished();
  const ok = await confirmDialog({
    title: publish ? 'Publish the duty chart?' : 'Unpublish the duty chart?',
    message: publish
      ? 'The chart is locked and the DRAFT mark is removed from the PDFs, so letters can be sent. These duties also count when duties are shared out in later exams. You can unpublish it again.'
      : 'You can change the duties again. PDFs will show the DRAFT mark until you publish.',
    confirmLabel: publish ? 'Publish' : 'Unpublish',
  });
  if (!ok) return;
  try {
    await apiSend('PATCH', '/duties/status', { cycle_id: cycleId, status: publish ? 'PUBLISHED' : 'DRAFT' });
    toast(publish ? 'Duty chart published' : 'Duty chart unpublished');
    await load();
  } catch (err) {
    toast(errorMessage(err, 'Could not change the status'), 'error');
  }
}

// ---- Rendering ----------------------------------------------------------------------------

function renderStatus() {
  const r = overview.roster;
  const box = $('rosterStatus');
  box.innerHTML = '';
  box.appendChild(isPublished()
    ? el('span', { class: 'chip chip-open' }, [el('i', { class: 'bi bi-lock-fill me-1' }), 'Duties published'])
    : el('span', { class: 'chip chip-reappear' }, overview.totals.assigned ? 'Duties not published yet' : 'Duties not made yet'));
  if (r.generated_at && $('slotsWrap')) {
    box.appendChild(el('div', { class: 'small text-muted mt-1' }, `Made on ${ddmmyyyy(r.generated_at.slice(0, 10))} at ${r.generated_at.slice(11, 16)}`));
  }

  // Say why a page cannot be used right now, and where to change that.
  const notice = $('lockNotice');
  if (!notice) return;
  notice.innerHTML = '';
  const show = (text, label) => notice.appendChild(el('div', { class: 'notice warn' }, [
    el('span', {}, text), el('a', { href: '/duties', class: 'btn btn-sm btn-outline-secondary' }, label),
  ]));
  if ($('loadWrap') || $('remWrap')) {
    if (!isPublished()) show('You can send emails after the duty chart is published.', 'Open duty chart');
  } else if (!$('unavailWrap') && isPublished()) {
    show('The duty chart is published, so this page is locked. Unpublish it to make changes.', 'Open duty chart');
  }
}

function renderChartActions() {
  const made = overview.totals.assigned > 0;
  const gen = $('generateBtn');
  gen.textContent = made ? 'Make duties again' : 'Make duties';
  gen.disabled = false;
  gen.className = `btn ${made ? 'btn-outline-secondary' : 'btn-primary'}${isPublished() ? ' d-none' : ''}`;
  const pub = $('publishBtn');
  pub.textContent = isPublished() ? 'Unpublish to make changes' : 'Publish';
  pub.disabled = false;
  pub.className = `btn ${made && !isPublished() ? 'btn-primary' : 'btn-outline-secondary'}`;

  const q = buildQuery({ cycle_id: cycleId });
  [['exportExcel', `/api/duties/excel${q}`], ['chartPdf', `/api/duties/chart-pdf${q}`]].forEach(([id, href]) => {
    $(id).href = made ? href : '#';
    $(id).classList.toggle('disabled', !made);
  });
}

function renderSettingsForm() {
  const r = overview.roster;
  const f = $('settingsForm');
  ['students_per_invigilator', 'min_per_slot', 'reserve_per_slot', 'max_per_day', 'max_duties_asst', 'max_duties_assoc', 'max_duties_prof',
    'room_threshold', 'per_room_small', 'per_room_large'].forEach((k) => { f[k].value = r[k]; });
  f.max_reserve_per_person.value = r.max_reserve_per_person ?? 1;
  f.reappear_centre.value = r.reappear_centre ?? '';
  f.exclude_own_department.checked = !!r.exclude_own_department;
  f.auto_raise_caps.checked = r.auto_raise_caps === undefined ? true : !!r.auto_raise_caps;
  f.reserve_asst_assoc_only.checked = r.reserve_asst_assoc_only === undefined ? true : !!r.reserve_asst_assoc_only;
  const raised = [['Assistant Professor', r.max_duties_asst, r.raised_asst], ['Associate Professor', r.max_duties_assoc, r.raised_assoc], ['Professor', r.max_duties_prof, r.raised_prof]]
    .filter(([, base, up]) => base > 0 && up > 0).map(([d, base, up]) => `${d} ${base} → ${base + up}`);
  $('raisedCapsNote').textContent = raised.length ? `Raised when the duties were last made: ${raised.join(', ')}` : '';
  renderRotationDepartments(r.rotation_departments || null);
  [...f.elements].forEach((input) => { input.disabled = isPublished(); });
}

function renderStats() {
  const t = overview.totals;
  const short = t.shortfall + t.reserve_shortfall + (t.deputy_shortfall || 0);
  const fact = (label, value, bad) => el('div', {}, [el('dt', {}, label), el('dd', bad ? { class: 'bad' } : {}, String(value))]);
  $('statsRow').innerHTML = '';
  $('statsRow').append(
    fact('Places still empty', short, short > 0),
    fact('Duties given', `${t.assigned} of ${t.required + t.reserve_required}`),
    fact('Staff on duty', `${t.staff_on_duty} of ${t.active_staff}`),
    fact('Duties per person', t.active_staff ? `${t.min_load} to ${t.max_load}` : '0'),
    ...(t.deputy_shortfall ? [fact('Centres without a deputy', t.deputy_shortfall, true)] : []),
  );
  $('statsNote').textContent = `${t.slots} sessions with ${t.rooms} room sittings in all. The duties needed include ${t.reserve_required} reserves.`;

  const alerts = $('alertWrap');
  alerts.innerHTML = '';
  const note = (text, warn, href, label) => alerts.appendChild(el('div', { class: `notice${warn ? ' warn' : ''}` }, [
    el('span', {}, text), href ? el('a', { href, class: 'btn btn-sm btn-outline-secondary' }, label) : '',
  ]));
  if (!overview.slots.length) { note('This exam has no papers yet, so there are no duties to give.', true, '/datesheets', 'All papers'); return; }
  if (!t.active_staff) note('There are no active staff to give duties to.', true, '/admin/staff', 'Add duty staff');
  const noSeating = overview.slots.filter((s) => !s.has_seating).length;
  if (noSeating) note(`${noSeating} of ${overview.slots.length} sessions have no rooms yet. Their number of teachers is only an estimate.`, true, '/seating', 'Allot rooms & seats');
  if (overview.orphans.length) note(`The date sheet has changed: ${overview.orphans.length} duties are in sessions that no longer exist. Make the duties again to clear them.`, true);
  if (isPublished()) note('Published. The next step is to send everyone their duty letter.', false, '/duties/letters', 'Duty letters');
  else if (t.assigned && !short && !noSeating) note('Every place is filled. Check the chart, then publish it.', false);
}

function dutyChip(slot, a) {
  const label = `${a.name} (${a.employee_code})`;
  const cls = { RESERVE: 'chip-neutral', DEPUTY: 'chip-open' }[a.role] || 'chip-regular';
  const content = [a.is_manual ? el('i', { class: 'bi bi-hand-index-thumb', title: 'Assigned by hand' }) : '', label];
  if (isPublished()) {
    return el('span', { class: `chip ${cls} me-1 mb-1 text-nowrap`, 'data-search': `${a.name} ${a.employee_code}`.toLowerCase() }, content);
  }
  const menu = el('ul', { class: 'dropdown-menu' }, [
    el('li', {}, el('button', { type: 'button', class: 'dropdown-item', onclick: () => replaceDuty(slot, a) }, [el('i', { class: 'bi bi-arrow-left-right me-2' }), 'Replace…'])),
    el('li', {}, el('button', { type: 'button', class: 'dropdown-item', onclick: () => swapDuty(slot, a) }, [el('i', { class: 'bi bi-shuffle me-2' }), 'Swap with…'])),
    el('li', {}, el('hr', { class: 'dropdown-divider' })),
    el('li', {}, el('button', { type: 'button', class: 'dropdown-item text-danger', onclick: () => removeDuty(slot, a) }, [el('i', { class: 'bi bi-x-lg me-2' }), 'Remove'])),
  ]);
  return el('span', { class: 'dropdown d-inline-block me-1 mb-1', 'data-search': `${a.name} ${a.employee_code}`.toLowerCase() }, [
    el('button', { type: 'button', class: `chip ${cls} border-0 text-nowrap`, 'data-bs-toggle': 'dropdown', 'aria-expanded': 'false', title: [a.designation, a.department_name].filter(Boolean).join(' · ') }, content),
    menu,
  ]);
}

function addButton(slot, role, room = null, centre = null) {
  if (isPublished()) return '';
  return el('button', { type: 'button', class: 'btn btn-sm btn-link p-0 small', onclick: () => addToSlot(slot, role, room, centre) }, [el('i', { class: 'bi bi-plus-circle me-1' }), 'Add']);
}

/** Reserves centre by centre, with the centre's Deputy Superintendent (set in the Superintendents card). */
function centresCell(s) {
  return (s.centres || []).map((c) => el('div', { class: 'py-1 border-bottom' }, [
    c.centre ? el('div', { class: 'small fw-semibold' }, [c.centre, el('span', { class: 'text-muted fw-normal' }, ` · ${c.rooms} rooms · ${c.students} st.`)]) : '',
    c.centre ? el('div', { class: `small ${c.deputy ? 'text-muted' : 'text-danger'}` }, `Deputy: ${c.deputy ? c.deputy.name : 'not assigned'}`) : '',
    el('div', { class: 'd-flex flex-wrap align-items-center gap-1' }, [
      el('span', { class: `small ${c.reserves.length < c.reserve_required ? 'text-danger fw-semibold' : 'text-muted'}`, style: 'min-width: 5.5rem' }, `Reserve ${c.reserves.length}/${c.reserve_required}`),
      ...c.reserves.map((a) => dutyChip(s, a)),
      c.reserves.length < c.reserve_required || !c.reserve_required ? addButton(s, 'RESERVE', null, c.centre) : '',
    ]),
  ]));
}

// ---- Superintendent and Deputy Superintendents (whole examination) ----------------------

async function pickWholeExamStaff(title) {
  const items = overview.staff_load.filter((l) => l.is_active).map((l) => ({
    value: l.staff_id,
    label: `${l.name} (${l.employee_code})`,
    sub: [l.designation, l.department_name].filter(Boolean).join(' · '),
    search: `${l.name} ${l.employee_code} ${l.department_name || ''}`.toLowerCase(),
    badges: [
      ...(wholeRole(l) ? [{ text: wholeRole(l), cls: 'chip-reappear' }] : []),
      ...(l.total ? [{ text: `${l.total} dut${l.total === 1 ? 'y' : 'ies'} (will be removed)`, cls: 'chip-neutral' }] : []),
    ],
  }));
  return pick({ title, items, emptyText: 'No active staff. Add them in Setup > Duty staff.' });
}

async function setWholeExamRole(url, body, okMessage) {
  try {
    const res = await apiSend('PUT', url, { cycle_id: cycleId, ...body });
    const removed = res.data.removed_duties || 0;
    toast(removed ? `${okMessage} ${removed} invigilation/reserve duty(ies) removed; make the duties again to fill those places.` : okMessage, removed ? 'warning' : 'success');
    await load();
  } catch (err) {
    toast(errorMessage(err, 'Could not save'), 'error');
  }
}

function renderRoles() {
  const wrap = $('rolesWrap');
  wrap.innerHTML = '';
  const locked = isPublished();
  const sup = overview.superintendent;
  const centres = overview.centre_deputies || [];
  const person = (p) => (p ? [el('span', { class: 'fw-semibold' }, p.name), el('span', { class: 'text-muted small' }, ` (${p.employee_code})${p.department_name ? ` · ${p.department_name}` : ''}`)]
    : el('span', { class: 'text-danger fw-semibold' }, 'Not assigned'));
  const actions = (p, onSet, onClear) => (locked ? '' : [
    el('button', { type: 'button', class: 'btn btn-sm btn-outline-primary me-1', onclick: onSet }, p ? 'Change' : 'Assign'),
    p ? el('button', { type: 'button', class: 'btn btn-sm btn-outline-danger', onclick: onClear }, 'Remove') : '',
  ]);

  const rows = [el('tr', {}, [
    el('td', { class: 'fw-semibold' }, 'Superintendent'),
    el('td', { class: 'small text-muted' }, `Whole examination · all centres · ${overview.slots.length} sessions`),
    el('td', {}, person(sup)),
    el('td', { class: 'text-end text-nowrap' }, actions(sup,
      async () => { const id = await pickWholeExamStaff('Superintendent of the whole examination'); if (id) setWholeExamRole('/duties/superintendent', { staff_id: id }, 'Superintendent set.'); },
      () => setWholeExamRole('/duties/superintendent', { staff_id: null }, 'Superintendent removed.'))),
  ])];
  centres.forEach((c) => rows.push(el('tr', { class: c.in_use ? '' : 'text-muted' }, [
    el('td', { class: 'fw-semibold' }, `Deputy Superintendent · ${c.centre}`),
    el('td', { class: 'small text-muted' }, c.in_use ? `${c.days} days · ${c.sessions} sessions · ${ddmmyyyy(c.first_date)} to ${ddmmyyyy(c.last_date)}` : 'No longer in the seating'),
    el('td', {}, person(c.deputy)),
    el('td', { class: 'text-end text-nowrap' }, actions(c.deputy,
      async () => { const id = await pickWholeExamStaff(`Deputy Superintendent · centre ${c.centre} (all sessions)`); if (id) setWholeExamRole('/duties/centre-deputy', { centre: c.centre, staff_id: id }, `Deputy Superintendent of ${c.centre} set.`); },
      () => setWholeExamRole('/duties/centre-deputy', { centre: c.centre, staff_id: null }, `Deputy Superintendent of ${c.centre} removed.`))),
  ])));

  wrap.append(
    el('div', { class: 'd-flex flex-wrap align-items-center justify-content-between gap-2 mb-2' }, [
      el('span', { class: 'small text-muted' }, 'The same person every day. They get no other duty.'),
    ]),
    centres.length ? '' : el('p', { class: 'small text-muted mb-2' }, 'Centres appear here after rooms and seats are allotted.'),
    el('div', { class: 'table-scroll' }, el('table', { class: 'table table-sm align-middle mb-0' }, [
      el('thead', {}, el('tr', {}, ['Role', 'Covers', 'Person', ''].map((h) => el('th', {}, h)))),
      el('tbody', {}, rows),
    ])),
  );
}

/** Invigilators: rooms as a card grid, centre by centre, when the session has seating; else one list. */
function invigilatorsCell(s) {
  if (!s.has_seating) {
    return el('div', { class: 'd-flex flex-wrap align-items-center gap-1' }, [...s.invigilators.map((a) => dutyChip(s, a)), addButton(s, 'INVIGILATOR')]);
  }
  const roomCard = (room) => el('div', { class: `room-card${room.shortfall ? ' is-short' : ''}` }, [
    el('div', { class: 'd-flex justify-content-between align-items-baseline gap-2' }, [
      el('span', { class: 'room-name text-truncate', title: room.room }, room.room),
      el('span', { class: `small text-nowrap ${room.shortfall ? 'text-danger fw-semibold' : 'text-muted'}` }, `${room.invigilators.length}/${room.required}`),
    ]),
    el('div', { class: 'room-meta' }, `${room.students} students`),
    room.courses && room.courses.length
      ? el('div', {
        class: 'room-courses',
        title: room.courses.map((c) => `${c.code} ${c.name}${(c.groups || []).map((g) => `\n   ${g.program}${g.semester ? ` · Sem ${g.semester}` : ''}`).join('')}`).join('\n'),
      }, room.courses.map((c) => c.code).join(', '))
      : '',
    el('div', { class: 'mt-1' }, [...room.invigilators.map((a) => dutyChip(s, a)), room.shortfall ? addButton(s, 'INVIGILATOR', room) : '']),
  ]);
  const byCentre = new Map();
  s.rooms.forEach((room) => {
    const c = room.centre || '';
    if (!byCentre.has(c)) byCentre.set(c, []);
    byCentre.get(c).push(room);
  });
  const blocks = [];
  byCentre.forEach((rooms, centre) => {
    const short = rooms.reduce((n, r) => n + r.shortfall, 0);
    blocks.push(el('div', { class: 'centre-title' }, [centre || 'Rooms',
      el('span', { class: 'text-muted fw-normal' }, ` · ${rooms.length} rooms · ${rooms.reduce((n, r) => n + r.students, 0)} students`),
      short ? el('span', { class: 'text-danger ms-1' }, `· ${short} empty`) : '']));
    blocks.push(el('div', { class: 'room-grid' }, rooms.map(roomCard)));
  });
  if (s.unroomed.length) {
    blocks.push(el('div', { class: 'centre-title' }, 'No room yet'));
    blocks.push(el('div', {}, s.unroomed.map((a) => dutyChip(s, a))));
  }
  return el('div', {}, blocks);
}

function requiredCell(slot) {
  if (slot.has_seating) {
    return el('div', {}, [el('span', { class: 'fw-semibold' }, String(slot.required)), el('div', { class: 'small text-muted text-nowrap' }, 'from seating')]);
  }
  if (isPublished()) return el('span', {}, String(slot.required));
  const input = el('input', {
    type: 'number', min: '0', max: '500', value: String(slot.required), class: 'form-control form-control-sm',
    style: 'width: 4.5rem', 'aria-label': 'Invigilators needed', title: `Computed: ${slot.computed_required}`,
  });
  input.addEventListener('change', () => {
    const v = input.value.trim();
    if (v === '' || Number(v) === slot.computed_required) setOverride(slot, null);
    else setOverride(slot, Number(v));
  });
  return el('div', {}, [
    input,
    slot.override_required !== null
      ? el('button', { type: 'button', class: 'btn btn-link btn-sm p-0 small', onclick: () => setOverride(slot, null) }, `reset (${slot.computed_required})`)
      : '',
  ]);
}

// ---- Re-appear examinations (duties assigned by hand; the rotation never touches them) ----

function renderReappear() {
  const wrap = $('reappearWrap');
  wrap.innerHTML = '';
  const list = overview.reappear || [];
  const assigned = list.reduce((n, s) => n + s.invigilators.length, 0);
  const empty = list.filter((s) => !s.invigilators.length).length;
  wrap.append(el('div', { class: 'd-flex flex-wrap align-items-center justify-content-between gap-2 mb-2' }, [
    el('span', { class: 'small text-muted' }, list.length
      ? `${list.length} session(s) · ${list.reduce((n, s) => n + s.total_students, 0)} students · ${assigned} duty(ies) assigned${empty ? ` · ${empty} session(s) without an invigilator` : ''}. `
      : ''),
  ]));
  if (!list.length) {
    const together = overview.roster.reappear_with_regular && (overview.reappear_papers || {}).papers;
    wrap.appendChild(el('p', { class: 'small text-muted mb-0' }, together
      ? 'Re-appear students are seated along with the regular students, and the invigilators of those rooms cover them. Change this on the Rooms & seats page.'
        + (overview.reappear_kept ? ` ${overview.reappear_kept} duty(ies) assigned by hand earlier are kept but not used; they come back if you choose Separate.` : '')
      : 'There are no re-appear papers in this exam.'));
    return;
  }
  const rows = list.map((s) => el('tr', {}, [
    el('td', { class: 'text-nowrap' }, [ddmmyyyy(s.exam_date), el('br'), el('span', { class: 'small text-muted' }, s.weekday)]),
    el('td', { class: 'text-nowrap small' }, s.time_slot_label),
    el('td', { class: 'small' }, s.papers.map((p) => el('div', { class: 'py-1 border-bottom' }, [
      el('span', { class: 'fw-semibold' }, p.course_code), ` ${p.course_name}`, el('br'),
      el('span', { class: 'text-muted' }, `${p.program} · Sem ${p.semester} · ${p.students} student${p.students === 1 ? '' : 's'}`),
    ]))),
    el('td', { class: 'text-center fw-semibold' }, String(s.total_students)),
    el('td', {}, el('div', { class: 'd-flex flex-wrap align-items-center gap-1' }, [
      ...s.invigilators.map((a) => dutyChip(s, a)),
      s.invigilators.length ? '' : el('span', { class: 'small text-danger fw-semibold me-1' }, 'Not assigned'),
      addButton(s, 'INVIGILATOR'),
    ])),
  ]));
  wrap.appendChild(el('div', { class: 'table-scroll' }, el('table', { class: 'table table-sm align-top mb-0' }, [
    el('thead', {}, el('tr', {}, [['Date'], ['Time'], ['Papers (course · programme · semester · students)', 'min-width: 26rem'], ['Students'], ['Invigilators', 'min-width: 18rem']]
      .map(([h, style]) => el('th', { style }, h)))),
    el('tbody', {}, rows),
  ])));
}

// ---- Duty chart: one session at a time, picked from a date / session strip --------------

const slotView = { key: null, all: false, gapsOnly: false };
const slotKey = (s) => `${s.exam_date}|${s.time_slot_id}`;
const slotShort = (s) => s.shortfall + s.reserve_shortfall + (s.deputy_shortfall || 0);
const sessionShort = (s) => (isMorning(s) ? 'Morning' : 'Evening');
const isMorning = (s) => (s.start_time ? s.start_time < '12:00' : /am/i.test((s.time_slot_label || '').split('-')[0]));

/** Everyone on duty in the session, for the staff search. */
function slotPeople(s) {
  const people = [...(s.invigilators || []), ...(s.reserves || []), ...(s.unroomed || [])];
  (s.rooms || []).forEach((r) => people.push(...r.invigilators));
  (s.centres || []).forEach((c) => people.push(...(c.reserves || [])));
  return people;
}
const slotMatches = (s, q) => slotPeople(s).some((a) => `${a.name} ${a.employee_code}`.toLowerCase().includes(q));

function sessionNav(slots) {
  const byDate = new Map();
  slots.forEach((s) => {
    if (!byDate.has(s.exam_date)) byDate.set(s.exam_date, []);
    byDate.get(s.exam_date).push(s);
  });
  const days = [];
  byDate.forEach((list, date) => {
    const active = !slotView.all && list.some((s) => slotKey(s) === slotView.key);
    days.push(el('div', { class: `session-day${active ? ' has-active' : ''}` }, [
      el('div', { class: 'day-label' }, `${ddmmyyyy(date).slice(0, 5)} · ${list[0].weekday.slice(0, 3)}`),
      el('div', { class: 'd-flex gap-1' }, list.map((s) => {
        const short = slotShort(s);
        const on = !slotView.all && slotKey(s) === slotView.key;
        return el('button', {
          type: 'button',
          class: `btn btn-sm ${on ? 'btn-primary' : (short ? 'btn-outline-danger' : 'btn-outline-secondary')}`,
          title: `${ddmmyyyy(s.exam_date)} ${s.time_slot_label} · ${s.total_students} students${short ? ` · ${short} empty` : ''}`,
          onclick: () => { slotView.key = slotKey(s); slotView.all = false; $('slotSearch').value = ''; renderSlots(); },
        }, [sessionShort(s), short ? el('span', { class: 'ms-1 fw-semibold' }, `(${short})`) : '']);
      })),
    ]));
  });

  const idx = slots.findIndex((s) => slotKey(s) === slotView.key);
  const go = (d) => {
    const n = slots[idx + d];
    if (n) { slotView.key = slotKey(n); slotView.all = false; renderSlots(); }
  };
  const gaps = slots.filter((s) => slotShort(s) > 0).length;
  const toggle = (id, label, prop) => el('div', { class: 'form-check form-switch mb-0' }, [
    el('input', {
      type: 'checkbox', class: 'form-check-input', id, ...(slotView[prop] ? { checked: 'checked' } : {}),
      onchange: (e) => { slotView[prop] = e.target.checked; renderSlots(); },
    }),
    el('label', { class: 'form-check-label small', for: id }, label),
  ]);
  return el('div', {}, [
    el('div', { class: 'd-flex flex-wrap align-items-center justify-content-between gap-2 mb-2' }, [
      el('div', { class: 'btn-group btn-group-sm' }, [
        el('button', { type: 'button', class: 'btn btn-outline-secondary', disabled: slotView.all || idx <= 0 ? 'disabled' : undefined, onclick: () => go(-1) }, [el('i', { class: 'bi bi-chevron-left' }), ' Previous']),
        el('button', { type: 'button', class: 'btn btn-outline-secondary', disabled: slotView.all || idx >= slots.length - 1 ? 'disabled' : undefined, onclick: () => go(1) }, ['Next ', el('i', { class: 'bi bi-chevron-right' })]),
      ]),
      el('div', { class: 'd-flex flex-wrap align-items-center gap-3' }, [
        el('span', { class: `small ${gaps ? 'text-danger fw-semibold' : 'text-success'}` }, gaps ? `${gaps} of ${slots.length} sessions have empty places (number in brackets)` : `All ${slots.length} sessions are full`),
        toggle('slotShowAll', 'Show all sessions', 'all'),
        slotView.all ? toggle('slotGapsOnly', 'Only with empty places', 'gapsOnly') : '',
      ]),
    ]),
    el('div', { class: 'session-nav' }, days),
  ]);
}

function sessionCard(s) {
  const short = slotShort(s);
  return el('div', { class: 'session-card' }, [
    el('div', { class: 'session-head' }, [
      el('div', {}, [
        el('span', { class: 'fw-semibold' }, `${ddmmyyyy(s.exam_date)} · ${s.weekday}`),
        el('span', { class: 'text-muted ms-2 small' }, `${sessionShort(s)} · ${s.time_slot_label}`),
      ]),
      el('span', { class: 'small text-muted' }, `${s.paper_count} papers · ${s.total_students} students`),
      el('button', {
        type: 'button', class: `btn btn-sm ${s.has_seating ? 'btn-outline-secondary' : 'btn-outline-primary'} py-0`,
        disabled: isPublished() ? 'disabled' : undefined, onclick: () => editSeating(s),
      }, [el('i', { class: 'bi bi-grid-3x3-gap me-1' }), s.has_seating ? `${s.rooms.length} rooms` : 'Seating']),
      el('div', { class: 'd-flex align-items-center gap-2 small' }, [el('span', { class: 'text-muted' }, 'Invigilators needed'), requiredCell(s)]),
      el('div', { class: 'ms-auto' }, short > 0 ? el('span', { class: 'chip chip-reappear' }, `${short} empty`) : el('span', { class: 'chip chip-open' }, [el('i', { class: 'bi bi-check-circle me-1' }), 'Full'])),
    ]),
    el('div', { class: 'row g-3' }, [
      el('div', { class: 'col-12 col-xl-9' }, invigilatorsCell(s)),
      el('div', { class: 'col-12 col-xl-3' }, [el('div', { class: 'centre-title' }, 'Deputies and reserves'), ...centresCell(s)]),
    ]),
  ]);
}

function renderSlots() {
  const wrap = $('slotsWrap');
  wrap.innerHTML = '';
  const slots = overview.slots;
  if (!slots.length) {
    wrap.appendChild(el('p', { class: 'text-muted mb-0' }, 'No exam sessions yet.'));
    return;
  }
  if (!slots.some((s) => slotKey(s) === slotView.key)) {
    slotView.key = slotKey(slots.find((s) => slotShort(s) > 0) || slots[0]);
  }
  const q = $('slotSearch').value.trim().toLowerCase();
  let shown;
  let note = '';
  if (q) {
    shown = slots.filter((s) => slotMatches(s, q));
    note = shown.length ? `${shown.length} session(s) with “${q}”` : `Nobody matching “${q}” is on duty.`;
  } else if (slotView.all) {
    shown = slotView.gapsOnly ? slots.filter((s) => slotShort(s) > 0) : slots;
    if (!shown.length) note = 'No session has empty places.';
  } else {
    shown = slots.filter((s) => slotKey(s) === slotView.key);
  }
  wrap.append(sessionNav(slots));
  if (note) wrap.appendChild(el('div', { class: 'small text-muted mt-2' }, note));
  shown.forEach((s) => wrap.appendChild(sessionCard(s)));
  applySearch();
}

function applySearch() {
  const q = $('slotSearch').value.trim().toLowerCase();
  document.querySelectorAll('#slotsWrap [data-search]').forEach((n) => {
    n.classList.toggle('opacity-25', !!q && !n.dataset.search.includes(q));
  });
}

// ---- Emailing duty letters -------------------------------------------------------------

/** "2026-11-30 16:04:05" -> "30-11 16:04" */
function shortStamp(ts) {
  const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(ts || '');
  return m ? `${m[3]}-${m[2]} ${m[4]}:${m[5]}` : (ts || '');
}

const hasEmail = (l) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test((l.email || '').trim());
/** On duty, has an email, and was never sent / failed / duties changed since sending. */
const needsLetter = (l) => hasLetter(l) && hasEmail(l)
  && (!l.letter_email?.status || l.letter_email.status === 'FAILED' || l.letter_email.changed);

/** Chip for an email log status s = {status, sent_at, email, error, changed} of staff_load row l. */
function emailStatusChip(l, s) {
  if (!hasEmail(l)) return el('span', { class: 'chip chip-neutral', title: 'Add an email address in Setup > Duty staff' }, 'No email');
  if (!s.status) return el('span', { class: 'chip chip-neutral' }, 'Not sent');
  if (s.status === 'FAILED') return el('span', { class: 'chip chip-reappear text-danger', title: `${shortStamp(s.sent_at)}: ${s.error || 'Sending failed'}` }, 'Failed');
  if (s.changed) return el('span', { class: 'chip chip-reappear', title: `Sent ${shortStamp(s.sent_at)} to ${s.email}. Duties changed since then, send again.` }, 'Changed since sent');
  return el('span', { class: 'chip chip-open', title: `Sent to ${s.email}` }, `Sent ${shortStamp(s.sent_at)}`);
}

const letterStatusChip = (l) => (hasLetter(l) ? emailStatusChip(l, l.letter_email || {}) : '');

/** Why emailing is not possible right now, or null when it is. */
function emailBlockedReason() {
  if (!overview.mail_configured) return 'Email is not set up on the server (SMTP settings in .env)';
  if (!isPublished()) return 'Publish the duty chart before emailing letters';
  return null;
}

let emailModalEl = null;

/** Send dialog. targets: one staff_load row (single send) or null (bulk). */
function openEmailDialog(single = null) {
  if (emailModalEl) emailModalEl.remove();
  const staffLoad = overview.staff_load;
  const pending = staffLoad.filter(needsLetter);
  const everyone = staffLoad.filter((l) => hasLetter(l) && hasEmail(l));
  const noEmail = staffLoad.filter((l) => hasLetter(l) && !hasEmail(l));
  let saved = {};
  try { saved = JSON.parse(sessionStorage.getItem('pdfOptions') || '{}'); } catch { saved = {}; }

  const serial = el('input', { type: 'text', class: 'form-control form-control-sm', maxlength: '60', placeholder: 'Optional starting serial, e.g. CUJ/Exam/Invigilation/2026/101 (each letter gets the next number)' });
  serial.value = saved.serial || '';
  const note = el('textarea', { class: 'form-control form-control-sm', rows: '2', maxlength: '2000', placeholder: 'Optional, printed at the end of the letter' });
  note.value = saved.note || '';
  const issuedOn = el('input', { type: 'date', class: 'form-control form-control-sm' });
  issuedOn.value = todayIso();
  const tag = el('select', { class: 'form-select form-select-sm' },
    [['', 'None'], ['Revised', 'Revised'], ['Re-Revised', 'Re-Revised'], ['Updated', 'Updated']].map(([v, t]) => el('option', { value: v }, t)));
  const cc = el('input', { type: 'text', class: 'form-control form-control-sm', maxlength: '400', placeholder: 'Optional, e.g. superintendent@cujammu.ac.in, coe@cujammu.ac.in' });
  cc.value = saved.cc || '';
  const ccList = () => [...new Set(cc.value.split(/[\s,;]+/).map((x) => x.trim()).filter(Boolean))];
  const ccInvalid = () => ccList().filter((x) => !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(x));

  const radios = single ? null : [
    ['pending', `Only those not sent yet, failed, or whose duties changed (${pending.length})`, pending],
    ['all', `Everyone on duty with an email (${everyone.length})`, everyone],
  ].map(([value, label], i) => el('div', { class: 'form-check' }, [
    el('input', { class: 'form-check-input', type: 'radio', name: 'emailWho', id: `emailWho_${value}`, value, ...(i === 0 ? { checked: 'checked' } : {}) }),
    el('label', { class: 'form-check-label small', for: `emailWho_${value}` }, label),
  ]));
  const bar = el('div', { class: 'progress-bar', role: 'progressbar', style: 'width:0%' });
  const progressWrap = el('div', { class: 'd-none' }, [
    el('div', { class: 'progress mb-1', style: 'height:8px' }, bar),
    el('div', { class: 'small text-muted', 'data-role': 'progress-text' }, ''),
    el('ul', { class: 'small text-danger mb-0 mt-2 ps-3', 'data-role': 'failures' }, []),
  ]);
  const sendBtn = el('button', { type: 'button', class: 'btn btn-primary' }, [el('i', { class: 'bi bi-send me-1' }), 'Send']);
  const stopBtn = el('button', { type: 'button', class: 'btn btn-outline-danger d-none' }, 'Stop');
  const closeBtn = el('button', { type: 'button', class: 'btn btn-secondary', 'data-bs-dismiss': 'modal' }, 'Close');

  emailModalEl = el('div', { class: 'modal fade', tabindex: '-1' }, el('div', { class: 'modal-dialog' }, el('div', { class: 'modal-content' }, [
    el('div', { class: 'modal-header' }, [
      el('h5', { class: 'modal-title' }, single ? `Email duty letter to ${single.name}` : 'Email duty letters'),
      el('button', { type: 'button', class: 'btn-close', 'data-bs-dismiss': 'modal' }),
    ]),
    el('div', { class: 'modal-body' }, [
      single
        ? el('p', { class: 'small' }, `${single.total} duty(ies). The letter PDF goes to ${single.email}.`)
        : el('div', { class: 'mb-3' }, [
          el('p', { class: 'small mb-2' }, 'Each person gets their own duty letter as a PDF attachment, with their duties listed in the email.'),
          ...radios,
          noEmail.length ? el('div', { class: 'small text-muted mt-2' }, `${noEmail.length} staff on duty have no email address and will be skipped (add it in Setup > Duty staff).`) : '',
        ]),
      el('div', { class: 'mb-2' }, [el('label', { class: 'form-label small mb-1' }, 'Date on the letter (blank = today)'), issuedOn]),
      el('div', { class: 'mb-2' }, [el('label', { class: 'form-label small mb-1' }, 'Serial Number'), serial]),
      el('div', { class: 'mb-2' }, [
        el('label', { class: 'form-label small mb-1' }, 'Header'), tag,
        el('div', { class: 'form-text' }, 'Printed as "(Revised)" on the letter; the email subject starts with it and says it replaces the earlier letter.'),
      ]),
      el('div', { class: 'mb-3' }, [el('label', { class: 'form-label small mb-1' }, 'Note'), note]),
      el('div', { class: 'mb-3' }, [
        el('label', { class: 'form-label small mb-1' }, 'CC (optional)'), cc,
        el('div', { class: 'form-text' }, single
          ? 'Up to 5 addresses, separated by commas. They get a copy of this letter.'
          : 'Up to 5 addresses, separated by commas. They get a copy of every letter sent (one email per person).'),
      ]),
      progressWrap,
    ]),
    el('div', { class: 'modal-footer' }, [stopBtn, closeBtn, sendBtn]),
  ])));
  document.body.appendChild(emailModalEl);
  const modal = bootstrap.Modal.getOrCreateInstance(emailModalEl);
  let stopped = false;
  let sentAny = false;
  stopBtn.addEventListener('click', () => { stopped = true; stopBtn.disabled = true; });
  emailModalEl.addEventListener('hidden.bs.modal', () => {
    stopped = true;
    emailModalEl.remove();
    emailModalEl = null;
    if (sentAny) load();
  });

  sendBtn.addEventListener('click', async () => {
    let targets = [single];
    if (!single) {
      const who = emailModalEl.querySelector('input[name="emailWho"]:checked')?.value;
      targets = who === 'all' ? everyone : pending;
    }
    if (!targets.length) {
      toast('Nobody to send to');
      return;
    }
    const bad = ccInvalid();
    if (bad.length || ccList().length > 5) {
      cc.classList.add('is-invalid');
      toast(bad.length ? `Not a valid CC address: ${bad.join(', ')}` : 'At most 5 CC addresses');
      return;
    }
    cc.classList.remove('is-invalid');
    if (!single && ccList().length && !window.confirm(`${ccList().join(', ')} will receive a copy of all ${targets.length} letters (${targets.length} emails). Continue?`)) return;
    try { sessionStorage.setItem('pdfOptions', JSON.stringify({ ...saved, serial: serial.value.trim(), note: note.value.trim(), cc: cc.value.trim() })); } catch { /* not remembered */ }
    sendBtn.disabled = true;
    stopBtn.classList.remove('d-none');
    progressWrap.classList.remove('d-none');
    emailModalEl.querySelectorAll('input, textarea').forEach((n) => { n.disabled = true; });
    const text = progressWrap.querySelector('[data-role="progress-text"]');
    const failures = progressWrap.querySelector('[data-role="failures"]');
    let ok = 0;
    let failed = 0;
    for (let i = 0; i < targets.length && !stopped; i += 1) {
      const l = targets[i];
      text.textContent = `Sending ${i + 1} of ${targets.length}: ${l.name}…`;
      try {
        const res = await apiSend('POST', '/duties/letters/email', {
          cycle_id: cycleId, staff_id: l.staff_id, serial: serial.value.trim(), note: note.value.trim(), tag: tag.value, issued_on: issuedOn.value || todayIso(), cc: ccList().join(','),
        });
        l.letter_email = res.data;
        sentAny = true;
        if (res.data.status === 'SENT') ok += 1;
        else { failed += 1; failures.appendChild(el('li', {}, `${l.name}: ${res.data.error || 'failed'}`)); }
      } catch (err) {
        failed += 1;
        failures.appendChild(el('li', {}, `${l.name}: ${err instanceof ApiError ? err.message : 'failed'}`));
        if (err instanceof ApiError && ['MAIL_NOT_CONFIGURED', 'ROSTER_NOT_PUBLISHED', 'VALIDATION'].includes(err.code)) break;
      }
      bar.style.width = `${Math.round(((i + 1) / targets.length) * 100)}%`;
    }
    text.textContent = `${stopped ? 'Stopped. ' : 'Done. '}${ok} sent${failed ? `, ${failed} failed` : ''}.`;
    stopBtn.classList.add('d-none');
    if ($('loadWrap') && (!single || failed)) renderLoad();
    if (single && !failed) {
      toast(`Duty letter emailed to ${single.name}`);
      modal.hide();
    }
  });
  modal.show();
}

const letterView = { q: '', show: 'duty' };

function renderLoad() {
  const wrap = $('loadWrap');
  wrap.innerHTML = '';
  // Only the staff the duty rules allow, plus anyone who has a duty or a letter anyway.
  const staff = overview.staff_load.filter((l) => l.in_rotation || l.total > 0 || hasLetter(l));
  const hidden = overview.staff_load.length - staff.length;
  const blocked = emailBlockedReason();
  const onDuty = staff.filter(hasLetter);
  const sentOk = onDuty.filter((l) => l.letter_email?.status === 'SENT' && !l.letter_email.changed).length;
  const allPdf = `/api/duties/letters-pdf${buildQuery({ cycle_id: cycleId })}`;

  if (onDuty.length) {
    wrap.appendChild(el('div', { class: 'd-flex flex-wrap align-items-center gap-2 mb-3' }, [
      el('button', {
        type: 'button', class: 'btn btn-primary', title: blocked || 'Email each person their own duty letter',
        ...(blocked ? { disabled: 'disabled' } : {}), onclick: () => openEmailDialog(),
      }, [el('i', { class: 'bi bi-send me-1' }), 'Email duty letters']),
      el('button', { type: 'button', class: 'btn btn-outline-secondary', onclick: () => downloadPdfWithOptions(allPdf) }, [el('i', { class: 'bi bi-download me-1' }), 'Download all letters (PDF)']),
      el('span', { class: 'text-muted' }, `${sentOk} of ${onDuty.length} letters sent${blocked ? `. ${blocked}` : ''}`),
    ]));
  }

  const search = el('input', { type: 'search', class: 'form-control', id: 'letterSearch', placeholder: 'Name, code or department' });
  search.value = letterView.q;
  const show = el('select', { class: 'form-select', id: 'letterShow' }, [
    ['duty', `Staff on duty (${onDuty.length})`], ['pending', `Letter still to send (${onDuty.filter(needsLetter).length})`],
    ['noemail', `On duty, no email address (${onDuty.filter((l) => !hasEmail(l)).length})`], ['all', `All staff (${staff.length})`],
  ].map(([v, t]) => el('option', { value: v }, t)));
  show.value = letterView.show;
  const list = el('div', { class: 'table-scroll' });
  wrap.append(el('div', { class: 'toolbar' }, [
    el('div', { class: 'grow', style: 'max-width: 340px' }, [el('label', { class: 'form-label', for: 'letterSearch' }, 'Find a person'), search]),
    el('div', { class: 'field', style: 'flex-basis: 300px' }, [el('label', { class: 'form-label', for: 'letterShow' }, 'Show'), show]),
  ]), list);
  if (hidden) wrap.appendChild(el('p', { class: 'small text-muted mt-2 mb-0' }, `${hidden} staff are not listed because their departments are not chosen in Duty rules.`));

  const dutyLine = (d) => `${ddmmyyyy(d.exam_date)} ${d.time_slot_label}${{ RESERVE: ' (reserve)', DEPUTY: ' (deputy)' }[d.role] || ''}${d.centre ? `, ${d.centre}` : ''}`;
  const row = (l) => el('tr', { class: l.is_active ? '' : 'text-muted' }, [
    el('td', {}, [
      el('div', { class: 'fw-semibold' }, [l.name, l.is_active ? '' : el('span', { class: 'chip chip-neutral ms-1' }, 'Inactive')]),
      el('div', { class: 'text-muted' }, [l.employee_code, l.department_name].filter(Boolean).join(' · ')),
    ]),
    el('td', {}, [
      wholeRole(l) ? el('div', {}, el('span', { class: 'chip chip-open' }, wholeRole(l))) : '',
      l.total ? el('details', {}, [
        el('summary', {
          class: l.max_duties != null && l.total > l.max_duties ? 'text-danger' : '',
          title: l.max_duties != null ? `Limit for ${l.designation}: ${l.max_duties}` : 'No limit for this designation',
        }, `${l.total} ${l.total === 1 ? 'duty' : 'duties'}${l.reserve ? `, ${l.reserve} as reserve` : ''}${l.max_duties != null ? ` (limit ${l.max_duties})` : ''}`),
        el('ul', { class: 'mb-0 ps-3' }, l.duties.map((d) => el('li', {}, dutyLine(d)))),
      ]) : (wholeRole(l) ? '' : 'None'),
    ]),
    el('td', { class: 'text-nowrap' }, letterStatusChip(l)),
    el('td', { class: 'text-end text-nowrap' }, hasLetter(l) ? [
      el('button', {
        type: 'button', class: 'btn btn-sm btn-outline-secondary me-1',
        onclick: () => downloadPdfWithOptions(`/api/duties/letters-pdf${buildQuery({ cycle_id: cycleId, staff_id: l.staff_id })}`),
      }, 'PDF'),
      el('button', {
        type: 'button', class: 'btn btn-sm btn-outline-secondary', title: blocked || (hasEmail(l) ? `Email letter to ${l.email}` : 'No email address'),
        ...(blocked || !hasEmail(l) ? { disabled: 'disabled' } : {}), onclick: () => openEmailDialog(l),
      }, 'Email'),
    ] : ''),
  ]);
  const draw = () => {
    letterView.q = search.value;
    letterView.show = show.value;
    const q = letterView.q.trim().toLowerCase();
    const keep = { duty: hasLetter, pending: needsLetter, noemail: (l) => hasLetter(l) && !hasEmail(l), all: () => true }[letterView.show];
    const shown = staff.filter((l) => keep(l) && (!q || `${l.name} ${l.employee_code} ${l.department_name || ''}`.toLowerCase().includes(q)));
    list.innerHTML = '';
    list.appendChild(shown.length ? el('table', { class: 'table align-middle' }, [
      el('thead', {}, el('tr', {}, ['Staff', 'Duties', 'Letter', ''].map((h) => el('th', {}, h)))),
      el('tbody', {}, shown.map(row)),
    ]) : el('p', { class: 'text-muted mb-0' }, onDuty.length || letterView.show === 'all' ? 'Nobody matches.' : 'No duties yet. Make them on the Duty chart page first.'));
  };
  search.addEventListener('input', draw);
  show.addEventListener('change', draw);
  draw();
}

// ---- Remuneration forms ----------------------------------------------------------------

let remReserve = true; // count reserve duties
let remPicked = null; // ticked staff ids; null = start with everyone who still needs the form
let remSending = false;

/** Paid duties of one person: done so far, still to come. */
function remDuties(l) {
  const r = l.remuneration;
  return { done: r.invigilator + (remReserve ? r.reserve : 0), left: r.invigilator_left + (remReserve ? r.reserve_left : 0) };
}

function renderRemuneration() {
  const wrap = $('remWrap');
  wrap.innerHTML = '';
  const rate = overview.remuneration_rate;
  const paid = overview.staff_load.filter((l) => remDuties(l).done + remDuties(l).left > 0);
  const complete = paid.filter((l) => remDuties(l).left === 0);
  const waiting = paid.length - complete.length;
  const sendable = complete.filter(hasEmail);
  const toSend = (l) => l.remuneration.status !== 'SENT' || l.remuneration.changed;
  if (!remPicked) remPicked = new Set(sendable.filter(toSend).map((l) => l.staff_id));
  const picked = sendable.filter((l) => remPicked.has(l.staff_id));
  const blocked = !overview.mail_configured ? 'Email is not set up on the server (SMTP settings in .env)'
    : (!isPublished() ? 'Publish the duty chart before emailing the forms' : null);
  const pdfUrl = (params = {}) => `/api/duties/remuneration-pdf${buildQuery({ cycle_id: cycleId, reserve: remReserve ? 1 : 0, ...params })}`;

  const reserveBox = el('input', { type: 'checkbox', class: 'form-check-input', id: 'remReserve' });
  reserveBox.checked = remReserve;
  reserveBox.addEventListener('change', () => { remReserve = reserveBox.checked; remPicked = null; renderRemuneration(); });

  wrap.append(
    el('p', { class: 'small text-muted mb-2' }, `For staff whose duties are all over. Each person is emailed their own "Remuneration for Invigilation Duties" with everything filled in (Rs. ${rate} per duty) except the PAN and the signature. Duties are taken from the roster, so untick anyone who was absent.`),
    el('div', { class: 'form-check mb-2' }, [reserveBox, el('label', { class: 'form-check-label small', for: 'remReserve' }, 'Count reserve duties')]),
  );
  if (!complete.length) {
    wrap.appendChild(el('p', { class: 'text-muted mb-0' }, waiting ? `Nobody has completed all their duties yet (${waiting} staff still have duties).` : 'No duties assigned yet.'));
    return;
  }

  wrap.append(
    el('div', { class: 'd-flex flex-wrap align-items-center gap-2 mb-2' }, [
      el('button', {
        type: 'button', class: 'btn btn-sm btn-primary', id: 'remSend', title: blocked || 'Email each ticked person their own form',
        ...(blocked || !picked.length ? { disabled: 'disabled' } : {}), onclick: () => sendRemuneration(picked),
      }, [el('i', { class: 'bi bi-send me-1' }), `Email forms to ${picked.length} staff`]),
      el('a', { href: pdfUrl(), class: 'btn btn-sm btn-outline-secondary' }, [el('i', { class: 'bi bi-file-earmark-pdf me-1' }), `All ${complete.length} forms (PDF)`]),
      el('span', { class: 'small text-muted' }, blocked || `Emailed: ${complete.filter((l) => !toSend(l)).length} of ${complete.length} staff who completed their duties${waiting ? `; ${waiting} still have duties` : ''}`),
    ]),
    el('div', { id: 'remProgress' }),
  );

  const allBox = el('input', { type: 'checkbox', class: 'form-check-input', 'aria-label': 'Tick everyone' });
  allBox.checked = sendable.length > 0 && picked.length === sendable.length;
  allBox.indeterminate = picked.length > 0 && picked.length < sendable.length;
  allBox.addEventListener('change', () => { remPicked = new Set(allBox.checked ? sendable.map((l) => l.staff_id) : []); renderRemuneration(); });
  const rows = complete.map((l) => {
    const box = el('input', { type: 'checkbox', class: 'form-check-input', 'aria-label': `Send to ${l.name}`, ...(hasEmail(l) ? {} : { disabled: 'disabled' }) });
    box.checked = hasEmail(l) && remPicked.has(l.staff_id);
    box.addEventListener('change', () => { remPicked[box.checked ? 'add' : 'delete'](l.staff_id); renderRemuneration(); });
    const { done } = remDuties(l);
    return el('tr', {}, [
      el('td', {}, box),
      el('td', {}, l.employee_code),
      el('td', {}, l.name),
      el('td', { class: 'small' }, l.designation || '—'),
      el('td', { class: 'small' }, l.department_name || '—'),
      el('td', {}, `${done}${remReserve && l.remuneration.reserve ? ` (${l.remuneration.reserve} reserve)` : ''}`),
      el('td', { class: 'text-nowrap' }, `Rs. ${(done * rate).toLocaleString('en-IN')}`),
      el('td', { class: 'text-nowrap' }, emailStatusChip(l, l.remuneration)),
      el('td', { class: 'text-end' }, el('a', { href: pdfUrl({ staff_id: l.staff_id }), class: 'btn btn-sm btn-link', title: 'Form PDF' }, el('i', { class: 'bi bi-file-earmark-pdf' }))),
    ]);
  });
  wrap.appendChild(el('div', { class: 'table-scroll' }, el('table', { class: 'table table-sm align-middle mb-0' }, [
    el('thead', {}, el('tr', {}, [el('th', {}, allBox), ...['Code', 'Name', 'Designation', 'Department', 'Duties', 'Amount', 'Form email', ''].map((h) => el('th', {}, h))])),
    el('tbody', {}, rows),
  ])));
  if (remSending) wrap.querySelectorAll('input, button').forEach((n) => { n.disabled = true; });
}

/** One request per person, so a big batch shows progress and never hits the request time limit. */
async function sendRemuneration(targets) {
  if (remSending) return;
  const ok = await confirmDialog({
    title: 'Email remuneration forms?',
    message: `${targets.length} staff will each get their own form by email.`,
    confirmLabel: 'Send',
  });
  if (!ok || remSending) return;
  remSending = true;
  const forCycle = cycleId;
  $('cycleSelect').disabled = true;
  renderRemuneration();
  const bar = el('div', { class: 'progress-bar', role: 'progressbar', style: 'width:0%' });
  const text = el('div', { class: 'small text-muted' }, '');
  const failures = el('ul', { class: 'small text-danger mb-0 ps-3' }, []);
  let stopped = false;
  const stop = el('button', { type: 'button', class: 'btn btn-sm btn-outline-danger', onclick: () => { stopped = true; stop.disabled = true; } }, 'Stop');
  const panel = el('div', { class: 'border rounded p-2 mb-2' }, [
    el('div', { class: 'd-flex align-items-center justify-content-between gap-2 mb-1' }, [text, stop]),
    el('div', { class: 'progress', style: 'height:8px' }, bar), failures,
  ]);
  $('remProgress')?.appendChild(panel);
  let sent = 0;
  let failed = 0;
  const fail = (l, why) => { failed += 1; failures.appendChild(el('li', {}, `${l.name}: ${why}`)); };
  for (let i = 0; i < targets.length && !stopped; i += 1) {
    const l = targets[i];
    text.textContent = `Sending ${i + 1} of ${targets.length}: ${l.name}…`;
    try {
      const { data } = await apiSend('POST', '/duties/remuneration/email', { cycle_id: forCycle, staff_id: l.staff_id, reserve: remReserve });
      Object.assign(l.remuneration, data);
      if (data.status === 'SENT') { sent += 1; remPicked.delete(l.staff_id); } else fail(l, data.error || 'failed');
    } catch (err) {
      fail(l, errorMessage(err, 'failed'));
      if (err instanceof ApiError && ['MAIL_NOT_CONFIGURED', 'ROSTER_NOT_PUBLISHED'].includes(err.code)) break;
    }
    bar.style.width = `${Math.round(((i + 1) / targets.length) * 100)}%`;
  }
  text.textContent = `${stopped ? 'Stopped. ' : 'Done. '}${sent} sent${failed ? `, ${failed} failed` : ''}.`;
  stop.remove();
  remSending = false;
  $('cycleSelect').disabled = false;
  renderRemuneration();
  $('remProgress')?.appendChild(panel);
}

async function renderUnavailability() {
  const wrap = $('unavailWrap');
  const res = await apiGet(`/duties/unavailability${buildQuery({ cycle_id: cycleId })}`);
  const items = res.data;
  wrap.innerHTML = '';
  wrap.appendChild(el('div', { class: 'd-flex justify-content-between align-items-center mb-2' }, [
    el('h2', { class: 'h6 fw-semibold mb-0' }, 'On leave'),
    el('button', { type: 'button', class: 'btn btn-primary', onclick: addUnavailability }, [el('i', { class: 'bi bi-plus-lg me-1' }), 'Mark someone on leave']),
  ]));
  wrap.appendChild(el('p', { class: 'text-muted' }, 'They are passed over on these dates and get the next duty they can take.'));
  if (!items.length) {
    wrap.appendChild(el('p', { class: 'text-muted small mb-0' }, 'Nobody is marked on leave for this exam.'));
    return;
  }
  wrap.appendChild(el('ul', { class: 'list-unstyled mb-0 small' }, items.map((u) => el('li', { class: 'd-flex justify-content-between align-items-start gap-2 py-1 border-bottom' }, [
    el('div', {}, [
      el('div', { class: 'fw-semibold' }, `${u.name} (${u.employee_code})`),
      el('div', { class: 'text-muted' }, `${ddmmyyyy(u.date_from)}${u.date_to !== u.date_from ? ` – ${ddmmyyyy(u.date_to)}` : ''} · ${u.time_slot_label || 'All day'}${u.reason ? ` · ${u.reason}` : ''}`),
    ]),
    el('button', { type: 'button', class: 'btn btn-sm btn-link text-danger p-0', title: 'Remove', onclick: () => deleteUnavailability(u) }, el('i', { class: 'bi bi-trash' })),
  ]))));
}

let unavailModalEl = null;
async function addUnavailability() {
  if (!staffList.length) staffList = (await apiGet('/admin/staff')).data.filter((s) => Number(s.is_active));
  const start = overview.cycle.start_date;
  if (!unavailModalEl) {
    unavailModalEl = el('div', { class: 'modal fade', tabindex: '-1' }, el('div', { class: 'modal-dialog' }, el('form', { class: 'modal-content', novalidate: 'novalidate' }, [
      el('div', { class: 'modal-header' }, [el('h5', { class: 'modal-title' }, 'Mark staff on leave'), el('button', { type: 'button', class: 'btn-close', 'data-bs-dismiss': 'modal' })]),
      el('div', { class: 'modal-body' }, [
        el('div', { class: 'mb-3' }, [el('label', { class: 'form-label', for: 'ua_staff' }, 'Staff member'), el('select', { class: 'form-select', id: 'ua_staff', name: 'staff_id' }), el('div', { class: 'invalid-text', 'data-error-for': 'staff_id' })]),
        el('div', { class: 'row g-2 mb-3' }, [
          el('div', { class: 'col-6' }, [el('label', { class: 'form-label', for: 'ua_from' }, 'From'), el('input', { type: 'date', class: 'form-control', id: 'ua_from', name: 'date_from' }), el('div', { class: 'invalid-text', 'data-error-for': 'date_from' })]),
          el('div', { class: 'col-6' }, [el('label', { class: 'form-label', for: 'ua_to' }, 'To'), el('input', { type: 'date', class: 'form-control', id: 'ua_to', name: 'date_to' }), el('div', { class: 'invalid-text', 'data-error-for': 'date_to' })]),
        ]),
        el('div', { class: 'mb-3' }, [el('label', { class: 'form-label', for: 'ua_slot' }, 'Session'), el('select', { class: 'form-select', id: 'ua_slot', name: 'time_slot_id' })]),
        el('div', { class: 'mb-0' }, [el('label', { class: 'form-label', for: 'ua_reason' }, 'Reason (optional)'), el('input', { type: 'text', class: 'form-control', id: 'ua_reason', name: 'reason', maxlength: '200', placeholder: 'e.g. Medical leave' })]),
      ]),
      el('div', { class: 'modal-footer' }, [el('button', { type: 'button', class: 'btn btn-secondary', 'data-bs-dismiss': 'modal' }, 'Cancel'), el('button', { type: 'submit', class: 'btn btn-primary' }, 'Save')]),
    ])));
    document.body.appendChild(unavailModalEl);
    unavailModalEl.querySelector('form').addEventListener('submit', async (e) => {
      e.preventDefault();
      const form = e.target;
      clearFieldErrors(form);
      const body = {
        staff_id: Number(form.staff_id.value) || null,
        date_from: form.date_from.value,
        date_to: form.date_to.value || form.date_from.value,
        time_slot_id: form.time_slot_id.value ? Number(form.time_slot_id.value) : null,
        reason: form.reason.value.trim() || null,
      };
      try {
        const res = await apiSend('POST', '/duties/unavailability', body);
        bootstrap.Modal.getOrCreateInstance(unavailModalEl).hide();
        const clashes = res.data.conflicting_duties;
        toast(clashes ? `Saved. ${clashes} existing duty(ies) are on those dates. Replace them on the Duty chart, or make the duties again.` : 'Saved', clashes ? 'warning' : 'success');
        await renderUnavailability();
      } catch (err) {
        if (err instanceof ApiError && err.fields) fieldErrorsFrom(err, form);
        toast(errorMessage(err, 'Could not save'), 'error');
      }
    });
  }
  const form = unavailModalEl.querySelector('form');
  clearFieldErrors(form);
  form.staff_id.innerHTML = '';
  form.staff_id.appendChild(el('option', { value: '' }, 'Select…'));
  staffList.forEach((s) => form.staff_id.appendChild(el('option', { value: String(s.id) }, `${s.name} (${s.employee_code})${s.department_name ? ` — ${s.department_name}` : ''}`)));
  form.time_slot_id.innerHTML = '';
  form.time_slot_id.appendChild(el('option', { value: '' }, 'All day'));
  timeSlots.forEach((t) => form.time_slot_id.appendChild(el('option', { value: String(t.id) }, t.label)));
  form.date_from.value = start;
  form.date_to.value = start;
  form.date_from.min = form.date_to.min = overview.cycle.start_date;
  form.date_from.max = form.date_to.max = overview.cycle.end_date;
  form.reason.value = '';
  bootstrap.Modal.getOrCreateInstance(unavailModalEl).show();
}

async function deleteUnavailability(u) {
  const ok = await confirmDialog({ title: 'Remove this leave?', message: `${u.name} will be available for duty again on these dates.`, confirmLabel: 'Remove', danger: true });
  if (!ok) return;
  try {
    await apiSend('DELETE', `/duties/unavailability/${u.id}`);
    toast('Removed');
    await renderUnavailability();
  } catch (err) {
    toast(errorMessage(err, 'Could not remove'), 'error');
  }
}

// ---- Seating: rooms of the cycle + automatic allotment ----------------------------------

let cycleRooms = [];
let roomPick = null;       // Set of ticked room ids (unsaved edits survive a reload of the same cycle)
let roomPickCycle = null;
let roomPickDirty = false;

async function renderSeatingTab() {
  try {
    cycleRooms = (await apiGet(`/duties/rooms${buildQuery({ cycle_id: cycleId })}`)).data;
  } catch (err) {
    // Never let the Seating tab break the rest of the page.
    $('cycleRoomsWrap').innerHTML = '';
    $('cycleRoomsWrap').appendChild(el('p', { class: 'text-danger small mb-0' }, errorMessage(err, 'Could not load the rooms')));
    return;
  }
  if (roomPickCycle !== cycleId || !roomPickDirty) {
    roomPick = new Set(cycleRooms.filter((r) => r.selected).map((r) => r.id));
    roomPickCycle = cycleId;
    roomPickDirty = false;
  }
  renderRoomPicker();
  renderAutoSeat();
  renderSessionSeats();
}

function renderRoomPicker() {
  const wrap = $('cycleRoomsWrap');
  wrap.innerHTML = '';
  wrap.appendChild(el('div', { class: 'd-flex flex-wrap justify-content-between align-items-center gap-2 mb-1' }, [
    el('h2', { class: 'step-title mb-0' }, [el('span', { class: 'step-no' }, '1'), 'Tick the rooms']),
    el('a', { href: '/admin/rooms', class: 'small' }, [el('i', { class: 'bi bi-pencil-square me-1' }), 'Edit room list']),
  ]));
  if (!cycleRooms.length) {
    wrap.appendChild(el('p', { class: 'text-muted small mb-0' }, ['No rooms yet. Add them, or upload the Seating Capacity Excel, in ', el('a', { href: '/admin/rooms' }, 'Setup > Rooms'), '.']));
    return;
  }
  const summary = el('div', { class: 'small mb-2' });
  const saveBtn = el('button', { type: 'button', class: 'btn btn-primary btn-sm', onclick: () => saveCycleRooms() }, [el('i', { class: 'bi bi-check2 me-1' }), 'Save rooms']);
  const list = el('div', { class: 'border rounded', style: 'max-height: 460px; overflow-y: auto;' });
  const refresh = () => {
    const picked = cycleRooms.filter((r) => roomPick.has(r.id));
    const seats = picked.reduce((n, r) => n + r.capacity, 0);
    const biggest = Math.max(0, ...overview.slots.map((s) => s.total_students || 0));
    summary.innerHTML = '';
    summary.appendChild(el('span', {}, `${picked.length} of ${cycleRooms.length} rooms ticked · ${seats} seats. Largest session: ${biggest} students.`));
    if (picked.length && seats < biggest) summary.appendChild(el('div', { class: 'text-danger' }, `Not enough seats for the largest session (${biggest - seats} short).`));
    if (roomPickDirty) summary.appendChild(el('div', { class: 'text-warning-emphasis' }, 'Changes not saved yet.'));
    saveBtn.disabled = !roomPickDirty;
    list.querySelectorAll('input[data-centre]').forEach((box) => {
      const ids = cycleRooms.filter((r) => r.centre === box.dataset.centre).map((r) => r.id);
      const n = ids.filter((id) => roomPick.has(id)).length;
      box.checked = n === ids.length;
      box.indeterminate = n > 0 && n < ids.length;
    });
    list.querySelectorAll('input[data-room]').forEach((box) => { box.checked = roomPick.has(Number(box.dataset.room)); });
  };
  const toggle = (ids, on) => {
    ids.forEach((id) => (on ? roomPick.add(id) : roomPick.delete(id)));
    roomPickDirty = true;
    refresh();
  };
  const centres = [...new Set(cycleRooms.map((r) => r.centre))];
  centres.forEach((centre) => {
    const rooms = cycleRooms.filter((r) => r.centre === centre);
    const cbox = el('input', { type: 'checkbox', class: 'form-check-input', 'data-centre': centre });
    cbox.addEventListener('change', () => toggle(rooms.map((r) => r.id), cbox.checked));
    list.appendChild(el('div', { class: 'px-2 py-1 bg-body-tertiary border-bottom' }, el('label', { class: 'form-check mb-0 small fw-semibold' }, [
      cbox, el('span', { class: 'form-check-label' }, `${centre} · ${rooms.length} room(s) · ${rooms.reduce((n, r) => n + r.capacity, 0)} seats`),
    ])));
    rooms.forEach((r) => {
      const box = el('input', { type: 'checkbox', class: 'form-check-input', 'data-room': String(r.id) });
      box.addEventListener('change', () => toggle([r.id], box.checked));
      list.appendChild(el('label', { class: 'form-check mb-0 px-2 py-1 ms-3 small d-block' }, [
        box,
        el('span', { class: `form-check-label${r.is_active ? '' : ' text-muted'}` }, [
          el('span', { class: 'fw-semibold' }, r.name),
          r.floor ? ` · ${r.floor}` : '',
          r.rows ? ` · ${r.rows.length} rows` : '',
          ` · ${r.capacity} seats`,
          el('span', { class: 'text-muted' }, ` (max ${r.paper_limit} per paper)`),
          r.is_active ? '' : el('span', { class: 'text-muted' }, ' · inactive'),
        ]),
      ]));
    });
  });
  wrap.appendChild(summary);
  wrap.appendChild(el('div', { class: 'd-flex flex-wrap gap-2 mb-2' }, [
    el('button', { type: 'button', class: 'btn btn-outline-secondary btn-sm', onclick: () => toggle(cycleRooms.filter((r) => r.is_active).map((r) => r.id), true) }, 'Tick all'),
    el('button', { type: 'button', class: 'btn btn-outline-secondary btn-sm', onclick: () => toggle(cycleRooms.map((r) => r.id), false) }, 'Clear'),
    saveBtn,
  ]));
  wrap.appendChild(list);
  refresh();
}

async function saveCycleRooms(quiet = false) {
  await apiSend('PUT', '/duties/rooms', { cycle_id: cycleId, room_ids: [...roomPick] });
  roomPickDirty = false;
  if (!quiet) toast('Rooms saved');
  await renderSeatingTab();
}

/** Every session with its rooms, to check or correct one of them by hand. */
function renderSessionSeats() {
  const wrap = $('sessionSeatsWrap');
  wrap.innerHTML = '';
  wrap.appendChild(el('h2', { class: 'step-title' }, [el('span', { class: 'step-no' }, '3'), 'Check each session']));
  if (!overview.slots.length) { wrap.appendChild(el('p', { class: 'text-muted mb-0' }, 'No exam sessions yet. Add papers to the date sheet first.')); return; }
  wrap.appendChild(el('div', { class: 'table-scroll' }, el('table', { class: 'table align-middle' }, [
    el('thead', {}, el('tr', {}, ['Date', 'Session', 'Students', 'Seated', 'Rooms', ''].map((h) => el('th', {}, h)))),
    el('tbody', {}, overview.slots.map((s) => {
      const seated = s.rooms.reduce((n, x) => n + x.students, 0);
      return el('tr', {}, [
        el('td', { class: 'text-nowrap' }, `${ddmmyyyy(s.exam_date)}, ${s.weekday}`),
        el('td', { class: 'text-nowrap' }, s.time_slot_label),
        el('td', {}, String(s.total_students)),
        el('td', {}, s.has_seating
          ? [String(seated), seated < s.total_students ? el('span', { class: 'chip chip-reappear ms-2' }, `${s.total_students - seated} not seated`) : '']
          : el('span', { class: 'chip chip-reappear' }, 'No seating yet')),
        el('td', {}, String(s.rooms.length)),
        el('td', { class: 'text-end' }, isPublished() ? '' : el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', onclick: () => editSeating(s) }, s.has_seating ? 'Change rooms' : 'Add rooms by hand')),
      ]);
    })),
  ])));
}

function renderSeatingUpload() {
  $('seatingTemplate').href = `/api/duties/seating/template${buildQuery({ cycle_id: cycleId })}`;
  $('seatingUploadBtn').disabled = isPublished();
}

function renderAutoSeat() {
  const wrap = $('autoSeatWrap');
  wrap.innerHTML = '';
  const withSeating = overview.slots.filter((s) => s.has_seating).length;
  const name = `autoSeatMode_${cycleId}`;
  const radio = (value, label, checked) => el('div', { class: 'form-check' }, [
    el('input', { type: 'radio', class: 'form-check-input', name, id: `${name}_${value}`, value, ...(checked ? { checked: 'checked' } : {}) }),
    el('label', { class: 'form-check-label small', for: `${name}_${value}` }, label),
  ]);
  const result = el('div', { class: 'mt-3' });
  const mode = () => (wrap.querySelector(`input[name="${name}"]:checked`) || {}).value || 'all';
  const blocked = isPublished() ? 'The duty chart is published. Unpublish it to change the seating.' : (!roomPick || !roomPick.size ? 'Tick the rooms first.' : '');
  const previewBtn = el('button', { type: 'button', class: 'btn btn-outline-secondary', onclick: () => runAllot(true) }, [el('i', { class: 'bi bi-eye me-1' }), 'Preview first']);
  const allotBtn = el('button', { type: 'button', class: 'btn btn-primary', onclick: () => runAllot(false) }, [el('i', { class: 'bi bi-check2 me-1' }), 'Seat students']);
  previewBtn.disabled = allotBtn.disabled = !!blocked;

  wrap.append(
    el('h2', { class: 'step-title' }, [el('span', { class: 'step-no' }, '2'), 'Seat the students']),
    reappearChoice(),
    el('div', { class: 'small mb-2' }, `${withSeating} of ${overview.slots.length} session(s) have seating now.`),
    radio('all', 'Seat every session (replaces any seating already there)', true),
    radio('empty', 'Seat only the sessions that have no seating yet', false),
    el('div', { class: 'd-flex flex-wrap gap-2 mt-2' }, [previewBtn, allotBtn]),
    blocked ? el('div', { class: 'small text-muted mt-2' }, blocked) : '',
    el('details', { class: 'mt-3' }, [
      el('summary', { class: 'text-primary' }, 'How students are seated'),
      el('ul', { class: 'text-muted mt-2 mb-0' }, [
        'Rooms are filled in the order of the room list.',
        'A class is seated continuously, room after room, and keeps the same rooms and seats for all its papers.',
        'All students of a department sit in one centre.',
        'Students of one paper never sit side by side at a desk; the seat between them stays empty or goes to another paper.',
      ].map((t) => el('li', {}, t))),
    ]),
    result,
  );

  async function runAllot(dryRun) {
    result.innerHTML = '';
    try {
      if (roomPickDirty) await saveCycleRooms(true);
      const m = mode();
      if (!dryRun) {
        const ok = await confirmDialog({
          title: 'Allot seating',
          message: m === 'all' ? 'This replaces the seating of every regular session with the automatic allotment. Continue?' : 'This seats the sessions that have no seating yet. Continue?',
          confirmLabel: 'Seat students',
        });
        if (!ok) return;
      }
      const res = (await apiSend('POST', '/duties/seating/auto', { cycle_id: cycleId, mode: m, dry_run: dryRun })).data;
      showAllotResult(result, res, dryRun);
      if (!dryRun) {
        toast(`Seating allotted for ${res.allotted} session(s)${res.unseated ? `, ${res.unseated} student(s) not seated` : ''}. Make the duties again to place teachers in these rooms.`, res.unseated ? 'error' : undefined);
        await load();
        showAllotResult($('autoSeatWrap').lastElementChild, res, false);
      }
    } catch (err) {
      toast(errorMessage(err, 'Could not allot the seating'), 'error');
    }
  }
}

// Re-appear papers: held separately (own centre, duties by hand), or seated along with the regular students.
function reappearChoice() {
  const n = overview.reappear_papers || { papers: 0, students: 0 };
  if (!n.papers) return '';
  const together = !!overview.roster.reappear_with_regular;
  const name = `reappearMode_${cycleId}`;
  const save = async (on) => {
    try {
      await apiSend('PUT', '/duties/settings', { cycle_id: cycleId, reappear_with_regular: on });
      toast(on ? 'Re-appear students will be seated along with regular students. Allot the seating again.' : 'Re-appear papers are separate again. Allot the seating again.');
    } catch (err) {
      toast(errorMessage(err, 'Could not change this setting'), 'error');
    }
    await load();
  };
  const radio = (on, label) => el('div', { class: 'form-check' }, [
    el('input', { type: 'radio', class: 'form-check-input', name, id: `${name}_${on ? 1 : 0}`, onchange: () => save(on), ...(on === together ? { checked: 'checked' } : {}), ...(isPublished() ? { disabled: 'disabled' } : {}) }),
    el('label', { class: 'form-check-label small', for: `${name}_${on ? 1 : 0}` }, label),
  ]);
  return el('div', { class: 'border rounded p-2 mb-2' }, [
    el('div', { class: 'small fw-semibold mb-1' }, `Re-appear papers (${n.papers} paper(s), ${n.students} students)`),
    radio(false, 'Separate: own centre, invigilators assigned by hand (Re-appear duties page)'),
    radio(true, 'Along with regular: seated after the regular classes on the free seats, by the same rules; each student keeps one seat for all papers'),
  ]);
}

function showAllotResult(box, res, dryRun) {
  box.innerHTML = '';
  if (!res.sessions.length) {
    box.appendChild(el('div', { class: 'alert alert-info py-2 small mb-0' }, `Nothing to allot: all ${res.kept} session(s) already have seating.`));
    return;
  }
  box.appendChild(el('div', { class: `alert ${res.unseated ? 'alert-warning' : 'alert-success'} py-2 small mb-2` }, [
    `${dryRun ? 'Preview (not saved)' : 'Saved'}: ${res.allotted} session(s), ${res.rooms} room(s) used, ${res.seated} students seated`,
    res.unseated ? `, ${res.unseated} not seated: tick more rooms (or rooms with more desks) and allot again.` : '.',
    res.kept ? ` ${res.kept} session(s) with seating kept.` : '',
  ]));
  const split = res.sessions.filter((x) => (x.split || []).length);
  if (split.length) {
    box.appendChild(el('div', { class: 'alert alert-warning py-2 small mb-2' },
      `${split.length} session(s) have a department in more than one centre, because no choice of centres was found that seats every department whole in the ticked rooms. Tick more rooms in one centre to keep them together.`));
  }
  const extra = res.sessions.reduce((n, x) => n + (x.reappear || 0), 0);
  if (extra) box.appendChild(el('div', { class: 'small mb-2' }, `Including ${extra} re-appear student(s), along with the regular classes.`));
  const noRoll = res.sessions.reduce((n, x) => n + (x.no_roll || 0), 0);
  if (noRoll) box.appendChild(el('div', { class: 'alert alert-warning py-2 small mb-2' }, `${noRoll} re-appear seat(s) have no roll number yet. A student keeps one seat for all papers only when the roll lists are uploaded before allotting: upload them on the Roll lists page, then allot again.`));
  const reseated = res.sessions.filter((x) => (x.reseated || []).length);
  if (reseated.length) {
    box.appendChild(el('div', { class: 'alert alert-warning py-2 small mb-2' }, [
      el('div', { class: 'fw-semibold' }, 'Re-appear students on another seat than usual (no seat is free on all their days; tick more rooms):'),
      ...reseated.map((x) => el('div', {}, `${ddmmyyyy(x.exam_date)}: ${x.reseated.join(', ')}`)),
    ]));
  }
  const clashes = res.sessions.filter((x) => (x.clashes || []).length);
  if (clashes.length) {
    box.appendChild(el('div', { class: 'alert alert-danger py-2 small mb-2' }, [
      el('div', { class: 'fw-semibold' }, 'Re-appear students who also have another paper in the same session (ignore those who do not write the re-appear paper shown):'),
      ...clashes.map((x) => el('div', {}, `${ddmmyyyy(x.exam_date)} ${x.time_slot_label}: ${x.clashes.join(', ')}`)),
    ]));
  }
  const moved = res.sessions.filter((x) => (x.moved || []).length);
  box.appendChild(moved.length
    ? el('div', { class: 'alert alert-warning py-2 small mb-2' }, `${moved.length} session(s) have a class away from its usual rooms, because the session could not be seated otherwise. Tick more rooms to keep every class in place.`)
    : el('div', { class: 'small text-success mb-2' }, 'Every class keeps the same rooms for all its papers.'));
  const rows = res.sessions.map((x) => el('tr', { class: x.unseated || (x.split || []).length || (x.moved || []).length ? 'table-warning' : '' }, [
    el('td', { class: 'text-nowrap' }, ddmmyyyy(x.exam_date)),
    el('td', { class: 'text-nowrap' }, x.time_slot_label),
    el('td', {}, String(x.registered)),
    el('td', {}, String(x.seated)),
    el('td', {}, String(x.rooms)),
    el('td', { class: 'small' }, x.unseated ? [el('b', {}, String(x.unseated)), el('div', { class: 'text-muted' },
      x.unseated_groups.map((g) => `${g.program} (Sem ${g.semester}) ${g.course_code}: ${g.students}`).join('; '))] : '—'),
    el('td', { class: 'small' }, (x.split || []).length ? x.split.map((d) => el('div', {}, `${d.department}: ${d.centres.map((k) => `${k.centre} ${k.students}`).join(', ')}`)) : '—'),
    el('td', { class: 'small' }, (x.moved || []).length ? x.moved.map((g) => el('div', {}, `${g.program} (Sem ${g.semester})`)) : '—'),
  ]));
  box.appendChild(el('div', { class: 'table-scroll', style: 'max-height: 420px; overflow-y: auto;' }, el('table', { class: 'table table-sm align-middle mb-0' }, [
    el('thead', {}, el('tr', {}, ['Date', 'Session', 'Registered', 'Seated', 'Rooms', 'Not seated', 'Split between centres', 'Not in usual rooms'].map((h) => el('th', {}, h)))),
    el('tbody', {}, rows),
  ])));
}

// ---- Settings ---------------------------------------------------------------------------

// Optional "departments in the rotation": nothing ticked = every department.
function renderRotationDepartments(chosen) {
  const list = $('rotDeptList');
  const picked = new Set((chosen || []).map(Number));
  const options = overview.department_options || [];
  list.innerHTML = '';
  if (!options.length) list.appendChild(el('div', { class: 'small text-muted' }, 'No active staff yet.'));
  options.forEach((d) => {
    const id = `rotDept_${d.id}`;
    const box = el('input', { type: 'checkbox', class: 'form-check-input', id, value: String(d.id), onchange: updateRotationSummary });
    box.checked = picked.has(d.id);
    list.appendChild(el('div', { class: 'form-check' }, [box, el('label', { class: 'form-check-label small', for: id }, `${d.name} (${d.staff})`)]));
  });
  // A chosen department with no active staff left still counts: show it so it can be unticked.
  [...picked].filter((pid) => !options.some((d) => d.id === pid)).forEach((pid) => {
    const id = `rotDept_${pid}`;
    const box = el('input', { type: 'checkbox', class: 'form-check-input', id, value: String(pid), onchange: updateRotationSummary });
    box.checked = true;
    list.appendChild(el('div', { class: 'form-check' }, [box, el('label', { class: 'form-check-label small text-muted', for: id }, `Department #${pid} (no active staff)`)]));
  });
  updateRotationSummary();
}

function pickedRotationDepartments() {
  return [...$('rotDeptList').querySelectorAll('input[type=checkbox]:checked')].map((b) => Number(b.value));
}

function updateRotationSummary() {
  const picked = new Set(pickedRotationDepartments());
  const staff = (overview.department_options || []).filter((d) => picked.has(d.id)).reduce((n, d) => n + d.staff, 0);
  $('rotDeptSummary').textContent = picked.size
    ? `Duties go only to staff of ${picked.size} department${picked.size === 1 ? '' : 's'} (${staff} active staff). You can still choose anyone by hand.`
    : 'None ticked, so staff of every department can be chosen.';
}

async function saveSettings(e) {
  e.preventDefault();
  const f = e.target;
  clearFieldErrors(f);
  const body = {
    cycle_id: cycleId,
    students_per_invigilator: Number(f.students_per_invigilator.value),
    min_per_slot: Number(f.min_per_slot.value),
    reserve_per_slot: Number(f.reserve_per_slot.value),
    max_reserve_per_person: Number(f.max_reserve_per_person.value),
    reappear_centre: f.reappear_centre.value.trim(),
    max_per_day: Number(f.max_per_day.value),
    max_duties_asst: Number(f.max_duties_asst.value),
    max_duties_assoc: Number(f.max_duties_assoc.value),
    max_duties_prof: Number(f.max_duties_prof.value),
    room_threshold: Number(f.room_threshold.value),
    per_room_small: Number(f.per_room_small.value),
    per_room_large: Number(f.per_room_large.value),
    exclude_own_department: f.exclude_own_department.checked,
    auto_raise_caps: f.auto_raise_caps.checked,
    reserve_asst_assoc_only: f.reserve_asst_assoc_only.checked,
    rotation_departments: pickedRotationDepartments(),
  };
  try {
    await apiSend('PUT', '/duties/settings', body);
    toast(overview.totals.assigned ? 'Rules saved. Make the duties again to use them.' : 'Rules saved');
    await load();
  } catch (err) {
    if (err instanceof ApiError && err.fields) fieldErrorsFrom(err, f);
    toast(errorMessage(err, 'Could not save the rules'), 'error');
  }
}

// ---- Boot -------------------------------------------------------------------------------

// ---- Attendance sheet by day / session / centre ---------------------------------------

/** Every attendance page (centre x session) of the roster, as the server builds them. */
function attendancePages() {
  const pages = [];
  (overview.slots || []).forEach((s) => {
    const centres = s.has_seating && s.centres && s.centres.length ? s.centres.map((c) => c.centre || 'All rooms') : ['All rooms'];
    centres.forEach((c) => pages.push({ date: s.exam_date, slot: String(s.time_slot_id), label: s.time_slot_label, centre: c }));
  });
  (overview.reappear || []).forEach((r) => pages.push({ date: r.exam_date, slot: String(r.time_slot_id), label: r.time_slot_label, centre: r.centre || 'Re-appear Examination' }));
  return pages;
}

function fillAttSelect(id, options, allLabel) {
  const sel = $(id);
  const current = sel.value;
  sel.innerHTML = '';
  sel.appendChild(el('option', { value: '' }, allLabel));
  options.forEach(([value, label]) => sel.appendChild(el('option', { value }, label)));
  sel.value = options.some(([v]) => v === current) ? current : '';
}

/** Refill the choices so each list only offers what exists with the other choices, then update the links. */
function renderAttendanceFilter() {
  if (!overview) return;
  const all = attendancePages();
  const date = $('attDate').value;
  const slot = $('attSlot').value;
  const centre = $('attCentre').value;
  const match = (p, skip) => (skip === 'date' || !date || p.date === date)
    && (skip === 'slot' || !slot || p.slot === slot) && (skip === 'centre' || !centre || p.centre === centre);
  const uniq = (rows) => [...new Map(rows).entries()];

  const dates = uniq(all.filter((p) => match(p, 'date')).map((p) => [p.date, ddmmyyyy(p.date)])).sort((a, b) => a[0].localeCompare(b[0]));
  fillAttSelect('attDate', dates, 'All days');
  const slots = uniq(all.filter((p) => match(p, 'slot')).map((p) => [p.slot, p.label]));
  fillAttSelect('attSlot', slots, 'All sessions');
  const centres = uniq(all.filter((p) => match(p, 'centre')).map((p) => [p.centre, p.centre])).sort((a, b) => a[0].localeCompare(b[0], undefined, { numeric: true }));
  fillAttSelect('attCentre', centres, 'All centres');

  const f = { cycle_id: cycleId, date: $('attDate').value || null, slot_id: $('attSlot').value || null, centre: $('attCentre').value || null };
  const count = all.filter((p) => (!f.date || p.date === f.date) && (!f.slot_id || p.slot === f.slot_id) && (!f.centre || p.centre === f.centre)).length;
  const ok = overview.totals.assigned > 0 && count > 0;
  const q = buildQuery(f);
  [['attFilterPdf', `/api/duties/attendance-pdf${q}`], ['attFilterExcel', `/api/duties/attendance-excel${q}`]].forEach(([id, href]) => {
    $(id).href = ok ? href : '#';
    $(id).classList.toggle('disabled', !ok);
  });
  $('attFilterInfo').textContent = overview.totals.assigned > 0
    ? `${count} attendance page${count === 1 ? '' : 's'} (one per centre per session).`
    : 'No duties yet. Make them on the Duty chart page first.';
}

// ---- Superintendent / Deputy centre summary ----------------------------------------------

function csDownload(params) {
  const href = `/api/duties/centre-summary-pdf${buildQuery({ cycle_id: cycleId, date: $('csDate').value || null, ...params })}`;
  downloadPdfWithOptions(href);
}

function renderCentreSummary() {
  if (!overview) return;
  const wrap = $('csWrap');
  wrap.innerHTML = '';
  if (overview.totals.assigned === 0) {
    wrap.appendChild(el('p', { class: 'text-muted mb-0' }, 'No duties yet. Make them on the Duty chart page first.'));
    return;
  }
  const dates = [...new Set([...(overview.slots || []), ...(overview.reappear || [])].map((s) => s.exam_date))].sort();
  const sel = $('csDate');
  const current = sel.value;
  sel.innerHTML = '';
  sel.appendChild(el('option', { value: '' }, 'All days'));
  dates.forEach((d) => sel.appendChild(el('option', { value: d }, ddmmyyyy(d))));
  sel.value = dates.includes(current) ? current : '';

  const btn = (label, params, cls = 'btn-outline-primary') => el('button', { type: 'button', class: `btn btn-sm ${cls}`, onclick: () => csDownload(params) },
    [el('i', { class: 'bi bi-file-earmark-pdf me-1' }), label]);

  const s = overview.superintendent;
  wrap.appendChild(el('div', { class: 'border rounded p-3 mb-3 d-flex flex-wrap align-items-center justify-content-between gap-2' }, [
    el('div', {}, [
      el('div', { class: 'small text-muted' }, 'Superintendent (all centres)'),
      el('div', { class: 'fw-semibold' }, s ? s.name : 'Not assigned yet'),
    ]),
    btn('Superintendent summary', { for: 'supdt' }, 'btn-primary'),
  ]));

  const centres = (overview.centre_deputies || []).filter((c) => c.in_use);
  if (!centres.length) {
    wrap.appendChild(el('p', { class: 'text-muted mb-0' }, 'No centres yet. Allot rooms and seats first.'));
    return;
  }
  wrap.appendChild(el('div', { class: 'd-flex flex-wrap align-items-center justify-content-between gap-2 mb-2' }, [
    el('div', { class: 'fw-semibold' }, 'Deputy Superintendents (own centre each)'),
    btn('All deputies in one PDF', { for: 'deputies' }, 'btn-outline-secondary'),
  ]));
  wrap.appendChild(el('div', { class: 'table-scroll' }, el('table', { class: 'table align-middle mb-0' }, [
    el('thead', {}, el('tr', {}, ['Centre', 'Deputy Superintendent', 'Days', 'Sessions', ''].map((h) => el('th', {}, h)))),
    el('tbody', {}, centres.map((c) => el('tr', {}, [
      el('td', { class: 'fw-semibold' }, c.centre),
      el('td', {}, c.deputy ? c.deputy.name : el('span', { class: 'text-danger' }, 'Not assigned')),
      el('td', {}, String(c.days)),
      el('td', {}, String(c.sessions)),
      el('td', { class: 'text-end' }, btn('Summary', { for: 'centre', centre: c.centre })),
    ]))),
  ])));
}

// ---- Seating plan (roll-wise, per room) + roll lists + seating capacity by session ---------

let rollSummary = null;

function renderSeatPlan() {
  const wrap = $('seatPlanWrap');
  if (!wrap || !overview) return;
  wrap.innerHTML = '';
  const slots = (overview.slots || []).filter((s) => s.has_seating);
  if (!slots.length) {
    wrap.appendChild(el('div', { class: 'alert alert-info py-2 small mb-2' }, 'No seating yet. Allot it on the Rooms & seats page first.'));
  }
  const sel = (id, label) => el('div', {}, [el('label', { class: 'form-label', for: id }, label), el('select', { class: 'form-select', id })]);
  const filters = el('div', { class: 'row g-2 mb-2' }, [
    el('div', { class: 'col-6 col-md-3' }, sel('spDate', 'Date')),
    el('div', { class: 'col-6 col-md-3' }, sel('spSlot', 'Session')),
    el('div', { class: 'col-6 col-md-3' }, sel('spCentre', 'Centre')),
    el('div', { class: 'col-6 col-md-3' }, sel('spRoom', 'Room')),
  ]);
  const info = el('div', { class: 'small text-muted mb-2' });
  const pdfBtn = el('button', { type: 'button', class: 'btn btn-primary' }, [el('i', { class: 'bi bi-file-earmark-pdf me-1' }), 'Room notices (PDF)']);
  const detailBtn = el('button', { type: 'button', class: 'btn btn-outline-secondary' }, [el('i', { class: 'bi bi-file-earmark-pdf me-1' }), 'Detailed, with absent column (PDF)']);
  const xlsBtn = el('a', { class: 'btn btn-outline-secondary', href: '#' }, [el('i', { class: 'bi bi-file-earmark-spreadsheet me-1' }), 'Seating capacity (Excel)']);
  wrap.append(filters, info, el('div', { class: 'd-flex flex-wrap gap-2' }, [pdfBtn, detailBtn, xlsBtn]));
  wrap.appendChild(el('details', { class: 'more' }, [el('summary', {}, 'What these files contain'), el('p', { class: 'text-muted mb-2' }, [
    'A notice for each room: the rows of the room with the roll number on every seat, and the room name in large letters. ',
    'Days on which the room has the same seating share one sheet; choose a date for a sheet of that day alone. Sheets are in order of centre. ',
    'The detailed version is one page per room per session with papers, roll ranges, an "Absent" column and invigilator signatures. Roll numbers come from the Roll lists page; ',
    "each programme's list runs on from room to room in order. Without a list the seat shows a serial number.",
  ]), el('p', { class: 'text-muted mb-0' }, 'The Excel has one sheet per session in the Seating Capacity layout (Building, Floor, Room, Desk Capacity, Seating Capacity, Alloted to) and a Summary sheet, for the date, session and centre chosen above.')]));

  const fill = (id, items, allLabel) => {
    const s = $(id);
    const cur = s.value;
    s.innerHTML = '';
    s.appendChild(el('option', { value: '' }, allLabel));
    items.forEach(([v, t]) => s.appendChild(el('option', { value: v }, t)));
    s.value = items.some(([v]) => v === cur) ? cur : '';
  };
  const current = () => ({ date: $('spDate').value || null, slot_id: $('spSlot').value || null, centre: $('spCentre').value || null, room: $('spRoom').value || null });
  const refresh = () => {
    let f = current();
    const inDate = slots.filter((s) => !f.date || s.exam_date === f.date);
    fill('spSlot', [...new Map(inDate.map((s) => [String(s.time_slot_id), s.time_slot_label])).entries()], 'All sessions');
    f = current();
    const inSlot = inDate.filter((s) => !f.slot_id || String(s.time_slot_id) === f.slot_id);
    const rooms = inSlot.flatMap((s) => s.rooms);
    fill('spCentre', [...new Map(rooms.map((r) => [r.centre, r.centre])).entries()].sort((a, b) => a[0].localeCompare(b[0], undefined, { numeric: true })), 'All centres');
    f = current();
    const inCentre = rooms.filter((r) => !f.centre || r.centre === f.centre);
    fill('spRoom', [...new Map(inCentre.map((r) => [r.room, r.room])).entries()].sort((a, b) => a[0].localeCompare(b[0], undefined, { numeric: true })), 'All rooms');
    f = current();
    const pages = inSlot.reduce((n, s) => n + s.rooms.filter((r) => (!f.centre || r.centre === f.centre) && (!f.room || r.room === f.room)).length, 0);
    info.textContent = `${pages} room seating${pages === 1 ? '' : 's'} in ${inSlot.length} session(s).`;
    pdfBtn.disabled = detailBtn.disabled = pages === 0;
    xlsBtn.href = `/api/duties/session-capacity-excel${buildQuery({ cycle_id: cycleId, date: f.date, slot_id: f.slot_id, centre: f.centre })}`;
  };
  fill('spDate', [...new Map(slots.map((s) => [s.exam_date, `${ddmmyyyy(s.exam_date)} (${s.weekday})`])).entries()].sort((a, b) => a[0].localeCompare(b[0])), 'All days');
  ['spDate', 'spSlot', 'spCentre', 'spRoom'].forEach((id) => $(id).addEventListener('change', refresh));
  refresh();
  pdfBtn.addEventListener('click', () => downloadPdfWithOptions(`/api/duties/seat-plan-pdf${buildQuery({ cycle_id: cycleId, ...current() })}`));
  detailBtn.addEventListener('click', () => downloadPdfWithOptions(`/api/duties/seat-plan-pdf${buildQuery({ cycle_id: cycleId, ...current(), style: 'detailed' })}`));
}

async function renderRolls() {
  const wrap = $('rollsWrap');
  if (!wrap) return;
  try {
    rollSummary = (await apiGet(`/duties/rolls${buildQuery({ cycle_id: cycleId })}`)).data;
  } catch (err) {
    wrap.innerHTML = '';
    wrap.appendChild(el('p', { class: 'text-danger small mb-0' }, errorMessage(err, 'Could not load the roll lists')));
    return;
  }
  wrap.innerHTML = '';
  const progs = rollSummary.programmes;
  const file = el('input', { type: 'file', accept: '.xlsx', class: 'd-none' });
  const result = el('div', { class: 'mt-2' });
  const uploadBtn = el('button', { type: 'button', class: 'btn btn-primary', onclick: () => file.click() }, [el('i', { class: 'bi bi-cloud-upload me-1' }), 'Upload roll lists']);
  const clearBtn = el('button', { type: 'button', class: 'btn btn-outline-danger ms-auto', disabled: rollSummary.total_rolls ? null : 'disabled' }, 'Remove all');
  wrap.append(
    el('p', { class: 'small text-muted mb-2' }, [
      'One list per programme + semester, in roll order (a cell may hold a range like 25BOT001-25BOT045; electives can have a list per paper; for re-appear students write Exam Type = Re-appear, no Course Code needed). ',
      'Download the template: its Programmes sheet has the names to use. Uploading a programme again replaces its list.',
    ]),
    el('div', { class: 'd-flex flex-wrap gap-2 mb-2' }, [
      el('a', { class: 'btn btn-outline-secondary', href: `/api/duties/rolls/template${buildQuery({ cycle_id: cycleId })}` }, [el('i', { class: 'bi bi-download me-1' }), 'Download template']),
      uploadBtn, clearBtn, file,
    ]),
    el('div', { class: 'small mb-2' }, `${rollSummary.with_rolls} of ${progs.length} programme(s) have a roll list · ${rollSummary.total_rolls} roll numbers.`),
    result,
  );
  if (progs.length) {
    wrap.appendChild(el('div', { class: 'table-scroll', style: 'max-height: 65vh; overflow-y: auto;' }, el('table', { class: 'table table-sm align-middle mb-0' }, [
      el('thead', {}, el('tr', {}, ['Programme', 'Sem', 'Students', 'Rolls', ''].map((h) => el('th', { class: 'small' }, h)))),
      el('tbody', {}, progs.map((p) => {
        const n = p.rolls + Object.values(p.paper_rolls).reduce((a, b) => a + b, 0);
        return el('tr', {}, [
          el('td', { class: 'small' }, p.program),
          el('td', { class: 'small' }, String(p.semester)),
          el('td', { class: 'small' }, String(p.students)),
          el('td', { class: 'small' }, Object.keys(p.paper_rolls).length ? `${p.rolls} + ${Object.entries(p.paper_rolls).map(([c, k]) => `${k} (${c})`).join(', ')}` : String(p.rolls)),
          el('td', {}, n === 0 ? el('span', { class: 'badge text-bg-light border' }, 'none') : p.complete ? el('span', { class: 'badge text-bg-success' }, 'ok') : el('span', { class: 'badge text-bg-warning' }, 'short')),
        ]);
      }).concat((rollSummary.reappear || []).map((p) => el('tr', {}, [
        el('td', { class: 'small' }, [p.program, ' ', el('span', { class: 'chip chip-reappear' }, `Re-appear ${p.code}`)]),
        el('td', { class: 'small' }, String(p.semester)),
        el('td', { class: 'small' }, String(p.students)),
        el('td', { class: 'small' }, String(p.rolls)),
        el('td', {}, el('span', { class: `badge ${p.rolls === 0 ? 'text-bg-light border' : p.rolls >= p.students ? 'text-bg-success' : 'text-bg-warning'}` }, p.rolls === 0 ? 'none' : p.rolls >= p.students ? 'ok' : 'short')),
      ])))),
    ])));
  } else {
    wrap.appendChild(el('p', { class: 'small text-muted mb-0' }, 'No papers on the date sheet of this exam yet.'));
  }

  clearBtn.addEventListener('click', async () => {
    if (!await confirmDialog({ title: 'Remove roll lists', message: 'Remove every roll list of this exam?', confirmLabel: 'Remove' })) return;
    try {
      await apiSend('DELETE', `/duties/rolls${buildQuery({ cycle_id: cycleId })}`);
      toast('Roll lists removed');
      await renderRolls();
    } catch (err) {
      toast(errorMessage(err, 'Could not remove the roll lists'), 'error');
    }
  });
  file.addEventListener('change', async () => {
    const f = file.files[0];
    file.value = '';
    if (!f) return;
    result.innerHTML = '';
    const send = async (dryRun) => {
      const fd = new FormData();
      fd.append('file', f);
      fd.append('cycle_id', String(cycleId));
      fd.append('dry_run', dryRun ? 'true' : 'false');
      return (await apiUpload('/duties/rolls/import', fd)).data;
    };
    try {
      const check = await send(true);
      if (check.warnings.length) {
        result.appendChild(el('div', { class: 'alert alert-warning py-2 small mb-2' }, [
          el('div', { class: 'fw-semibold' }, `${check.warnings.length} note(s):`),
          el('ul', { class: 'mb-0' }, check.warnings.slice(0, 30).map((w) => el('li', {}, `${w.row ? `Row ${w.row}: ` : ''}${w.message}`))),
        ]));
      }
      const ok = await confirmDialog({ title: 'Upload roll lists', message: `${check.rolls} roll numbers in ${check.lists} list(s). This replaces the lists of those programmes. Continue?`, confirmLabel: 'Upload' });
      if (!ok) return;
      const res = await send(false);
      toast(`Saved ${res.rolls} roll numbers in ${res.lists} list(s)`);
      await renderRolls();
    } catch (err) {
      if (err instanceof ApiError && err.rows && err.rows.length) {
        result.appendChild(el('div', { class: 'table-scroll', style: 'max-height:14rem;overflow-y:auto;' }, el('table', { class: 'table table-sm mb-2' }, [
          el('thead', { class: 'table-danger' }, el('tr', {}, ['Row', 'Field', 'Message'].map((h) => el('th', {}, h)))),
          el('tbody', {}, err.rows.map((r) => el('tr', {}, [el('td', {}, String(r.row ?? '')), el('td', {}, r.field || ''), el('td', {}, r.message)]))),
        ])));
      }
      toast(errorMessage(err, 'Could not upload the roll lists'), 'error');
    }
  });
}

/** What load() draws: [element that must be on the page, function]. */
const PARTS = [
  ['rosterStatus', renderStatus],
  ['statsRow', renderStats],
  ['generateBtn', renderChartActions],
  ['slotsWrap', renderSlots],
  ['settingsForm', renderSettingsForm],
  ['rolesWrap', renderRoles],
  ['reappearWrap', renderReappear],
  ['loadWrap', renderLoad],
  ['remWrap', () => { remPicked = null; renderRemuneration(); }],
  ['attDate', renderAttendanceFilter],
  ['csWrap', renderCentreSummary],
  ['seatPlanWrap', renderSeatPlan],
  ['seatingUploadBtn', renderSeatingUpload],
  ['cycleRoomsWrap', renderSeatingTab],
  ['rollsWrap', renderRolls],
  ['unavailWrap', renderUnavailability],
];

async function load() {
  history.replaceState(null, '', location.pathname + buildQuery({ cycle_id: cycleId }));
  overview = (await apiGet(`/duties${buildQuery({ cycle_id: cycleId })}`)).data;
  await Promise.all(PARTS.filter(([id]) => $(id)).map(([, draw]) => draw()));
}

/** A download link: PDFs ask for date / serial number first; does nothing while disabled. */
function bindDownload(id, pdf) {
  $(id)?.addEventListener('click', (e) => {
    const off = $(id).classList.contains('disabled');
    if (pdf || off) e.preventDefault();
    if (pdf && !off) downloadPdfWithOptions($(id).getAttribute('href'));
  });
}

async function init() {
  const [cyclesRes, metaRes] = await Promise.all([apiGet('/admin/cycles'), apiGet('/meta')]);
  timeSlots = metaRes.data.time_slots;
  cycleId = setupCyclePicker(cyclesRes.data, (id) => {
    cycleId = id;
    load().catch((err) => { console.error(err); toast(errorMessage(err, 'Could not load this exam'), 'error'); });
  });
  if (!cycleId) {
    $('main').querySelectorAll('.card-surface, .toolbar').forEach((n) => n.remove());
    $('main').appendChild(el('div', { class: 'notice' }, [el('span', {}, 'There is no exam yet.'), el('a', { href: '/admin/sessions-cycles', class: 'btn btn-sm btn-primary' }, 'Create an exam')]));
    return;
  }

  $('generateBtn')?.addEventListener('click', generate);
  $('publishBtn')?.addEventListener('click', togglePublish);
  $('settingsForm')?.addEventListener('submit', saveSettings);
  $('rotDeptClear')?.addEventListener('click', () => {
    $('rotDeptList').querySelectorAll('input[type=checkbox]').forEach((b) => { b.checked = false; });
    updateRotationSummary();
  });
  $('slotSearch')?.addEventListener('input', renderSlots);
  const seatingFile = $('seatingFile');
  $('seatingUploadBtn')?.addEventListener('click', () => seatingFile.click());
  seatingFile?.addEventListener('change', async () => {
    const file = seatingFile.files[0];
    seatingFile.value = '';
    if (file) await uploadSeating(file);
  });
  ['attDate', 'attSlot', 'attCentre'].forEach((id) => $(id)?.addEventListener('change', renderAttendanceFilter));
  bindDownload('chartPdf', true);
  bindDownload('exportExcel', false);
  bindDownload('attFilterPdf', true);
  bindDownload('attFilterExcel', false);

  await load();
}

init().catch((err) => {
  console.error(err);
  toast('Could not load this page. Please refresh.', 'error');
});


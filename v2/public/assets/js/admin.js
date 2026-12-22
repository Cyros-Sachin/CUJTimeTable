import { apiGet, apiSend, apiUpload, ApiError, buildQuery } from './api.js';
import { toast, confirmDialog, openFormModal, closeFormModal, formModalErrors, ddmmyyyy, el } from './ui.js';

const root = document.getElementById('adminTabRoot');
const tab = root.dataset.tab;

function todayIso() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function table(headers, rows) {
  return el('table', { class: 'table align-middle mb-0' }, [
    el('thead', {}, el('tr', {}, headers.map((h) => el('th', {}, h)))),
    el('tbody', {}, rows),
  ]);
}

function actionsCell(onEdit, onDelete) {
  return el('td', { class: 'text-end' }, [
    onEdit ? el('button', { type: 'button', class: 'btn btn-sm btn-link', onclick: onEdit }, el('i', { class: 'bi bi-pencil' })) : '',
    onDelete ? el('button', { type: 'button', class: 'btn btn-sm btn-link text-danger', onclick: onDelete }, el('i', { class: 'bi bi-trash' })) : '',
  ]);
}

// ---- Excel/CSV bulk import card (Departments, Programs, Coordinators) -------------------
function importCard({ resource, label, onImported }) {
  let file = null;
  const input = el('input', { type: 'file', accept: '.xlsx,.csv', class: 'd-none' });
  const fileName = el('span', { class: 'small fw-semibold' });
  const result = el('div', { class: 'mt-2' });
  const validateBtn = el('button', { type: 'button', class: 'btn btn-outline-secondary btn-sm', disabled: 'disabled' }, 'Validate only');
  const uploadBtn = el('button', { type: 'button', class: 'btn btn-primary btn-sm', disabled: 'disabled' }, 'Upload');

  input.addEventListener('change', () => {
    file = input.files[0] || null;
    fileName.textContent = file ? file.name : '';
    result.innerHTML = '';
    validateBtn.disabled = uploadBtn.disabled = !file;
  });

  async function run(dryRun) {
    if (!file) return;
    result.innerHTML = '';
    const fd = new FormData();
    fd.append('file', file);
    fd.append('dry_run', dryRun ? 'true' : 'false');
    try {
      const res = await apiUpload(`/admin/${resource}/import`, fd);
      const d = res.data;
      const updatedNote = d.updated ? `; ${d.updated} existing ${dryRun ? 'will be updated' : 'updated'}` : '';
      const skippedNote = d.skipped
        ? (d.updated !== undefined ? `; ${d.skipped} already up to date` : `; ${d.skipped} already exist${dryRun ? ' and will be skipped' : 'ed'}`)
        : '';
      if (dryRun) {
        result.appendChild(el('p', { class: 'text-success small mb-0' }, `${d.valid} new ${label} ready to add${updatedNote}${skippedNote}.`));
      }
      if (d.warnings && d.warnings.length) {
        result.appendChild(el('div', { class: 'alert alert-warning py-2 small mt-2 mb-0' }, [
          el('div', { class: 'fw-semibold' }, `${d.warnings.length} row(s) skipped:`),
          el('ul', { class: 'mb-0', style: 'max-height:10rem;overflow-y:auto;' }, d.warnings.map((w) => el('li', {}, `Row ${w.row}: ${w.message}`))),
        ]));
      }
      if (!dryRun) {
        toast(`${d.inserted} ${label} added${updatedNote}${skippedNote}`);
        file = null;
        input.value = '';
        fileName.textContent = '';
        validateBtn.disabled = uploadBtn.disabled = true;
        await onImported(d);
      }
    } catch (err) {
      if (err instanceof ApiError && err.rows && err.rows.length) {
        const tbl = el('table', { class: 'table table-sm mb-0' }, [
          el('thead', { class: 'table-danger' }, el('tr', {}, ['Row', 'Field', 'Message'].map((h) => el('th', {}, h)))),
          el('tbody', {}, err.rows.map((r) => el('tr', {}, [el('td', {}, String(r.row)), el('td', {}, r.field), el('td', {}, r.message)]))),
        ]);
        result.appendChild(el('div', { class: 'table-scroll', style: 'max-height:14rem;overflow-y:auto;' }, tbl));
      } else {
        toast(err instanceof ApiError ? err.message : 'Upload failed', 'error');
      }
    }
  }
  validateBtn.addEventListener('click', () => run(true));
  uploadBtn.addEventListener('click', () => run(false));

  return el('div', { class: 'card-surface p-3' }, [
    el('div', { class: 'd-flex flex-wrap align-items-center justify-content-between mb-2' }, [
      el('h3', { class: 'h6 fw-semibold mb-0' }, `Bulk add ${label} from Excel`),
      el('a', { href: `/api/admin/${resource}/template`, class: 'small' }, [el('i', { class: 'bi bi-download me-1' }), 'Download template']),
    ]),
    el('div', { class: 'd-flex flex-wrap align-items-center gap-2' }, [
      el('button', { type: 'button', class: 'btn btn-outline-secondary btn-sm', onclick: () => input.click() }, [el('i', { class: 'bi bi-cloud-upload me-1' }), 'Choose .xlsx / .csv']),
      input, fileName, validateBtn, uploadBtn,
    ]),
    result,
  ]);
}

// ---- Generic simple-resource CRUD (Departments, Subject Types, Time Slots) ----
async function renderSimpleCrud({ resource, title, fields, columns, deleteNote, importLabel }) {
  root.innerHTML = '<div class="skeleton" style="height:240px"></div>';
  const rows = (await apiGet(`/admin/${resource}`)).data;

  const addBtn = el('button', { type: 'button', class: 'btn btn-primary' }, [el('i', { class: 'bi bi-plus-lg me-1' }), `Add ${title.toLowerCase()}`]);
  addBtn.addEventListener('click', () => openCreateEdit());

  const wrap = el('div', { class: 'd-flex flex-column gap-3' }, [
    importLabel ? importCard({
      resource, label: importLabel,
      onImported: async () => renderTable((await apiGet(`/admin/${resource}`)).data),
    }) : '',
    el('div', { class: 'd-flex justify-content-end' }, addBtn),
    el('div', { class: 'card-surface p-0', id: 'crudTableWrap' }),
  ]);
  root.innerHTML = '';
  root.appendChild(wrap);

  renderTable(rows);

  function renderTable(items) {
    const tableWrap = document.getElementById('crudTableWrap');
    tableWrap.innerHTML = '';
    if (!items.length) {
      tableWrap.appendChild(el('p', { class: 'text-muted mb-0 p-3' }, `No ${title.toLowerCase()}s yet.`));
      return;
    }
    const headers = [...columns.map((c) => c.label), ''];
    const bodyRows = items.map((item) => el('tr', {}, [
      ...columns.map((c) => el('td', {}, String(c.render ? c.render(item) : item[c.key] ?? ''))),
      actionsCell(() => openCreateEdit(item), () => doDelete(item)),
    ]));
    tableWrap.appendChild(el('div', { class: 'table-scroll' }, table(headers, bodyRows)));
  }

  async function openCreateEdit(item) {
    const values = await openFormModal({
      title: item ? `Edit ${title.toLowerCase()}` : `Add ${title.toLowerCase()}`,
      fields,
      initialValues: item || {},
    });
    if (!values) return;
    try {
      if (item) await apiSend('PUT', `/admin/${resource}/${item.id}`, values);
      else await apiSend('POST', `/admin/${resource}`, values);
      toast(`${title} ${item ? 'updated' : 'created'}`);
      closeFormModal();
      const refreshed = (await apiGet(`/admin/${resource}`)).data;
      renderTable(refreshed);
    } catch (err) {
      if (err instanceof ApiError) {
        if (err.fields) formModalErrors(err);
        toast(err.message, 'error');
      }
    }
  }

  async function doDelete(item) {
    const ok = await confirmDialog({
      title: `Remove ${title.toLowerCase()}`,
      message: deleteNote ? deleteNote(item) : `This ${title.toLowerCase()} will be removed.`,
      confirmLabel: 'Remove',
      danger: true,
    });
    if (!ok) return;
    try {
      await apiSend('DELETE', `/admin/${resource}/${item.id}`);
      toast(`${title} removed`);
      const refreshed = (await apiGet(`/admin/${resource}`)).data;
      renderTable(refreshed);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Could not delete', 'error');
    }
  }
}

async function renderDepartments() {
  await renderSimpleCrud({
    resource: 'departments', title: 'Department',
    fields: [{ name: 'code', label: 'Code', type: 'text' }, { name: 'name', label: 'Name', type: 'text' }],
    columns: [{ key: 'code', label: 'Code' }, { key: 'name', label: 'Name' }],
    deleteNote: (d) => `"${d.name}" will be deactivated if it has programs, or deleted otherwise.`,
    importLabel: 'departments',
  });
}

async function renderTimeSlots() {
  await renderSimpleCrud({
    resource: 'time-slots', title: 'Time slot',
    fields: [
      { name: 'start_time', label: 'Start time', type: 'time' },
      { name: 'end_time', label: 'End time', type: 'time' },
    ],
    columns: [{ key: 'label', label: 'Label' }, { key: 'start_time', label: 'Start' }, { key: 'end_time', label: 'End' }],
    deleteNote: (d) => `"${d.label}" will be deactivated if used by entries, or deleted otherwise.`,
  });
}

async function renderPrograms() {
  root.innerHTML = '<div class="skeleton" style="height:240px"></div>';
  const [rows, meta] = await Promise.all([apiGet('/admin/programs'), apiGet('/meta')]);
  const items = rows.data;
  const departments = meta.data.departments;

  const addBtn = el('button', { type: 'button', class: 'btn btn-primary' }, [el('i', { class: 'bi bi-plus-lg me-1' }), 'Add program']);
  addBtn.addEventListener('click', () => openCreateEdit());

  root.innerHTML = '';
  root.appendChild(el('div', { class: 'd-flex flex-column gap-3' }, [
    importCard({ resource: 'programs', label: 'programs', onImported: async () => renderTable((await apiGet('/admin/programs')).data) }),
    el('div', { class: 'd-flex justify-content-end' }, addBtn),
    el('div', { class: 'card-surface p-0', id: 'crudTableWrap' }),
  ]));
  renderTable(items);

  function renderTable(list) {
    const wrap = document.getElementById('crudTableWrap');
    wrap.innerHTML = '';
    if (!list.length) { wrap.appendChild(el('p', { class: 'text-muted mb-0 p-3' }, 'No programs yet.')); return; }
    const bodyRows = list.map((p) => el('tr', {}, [
      el('td', {}, p.code), el('td', {}, p.name), el('td', {}, p.department_name), el('td', {}, String(p.total_semesters)),
      actionsCell(() => openCreateEdit(p), () => doDelete(p)),
    ]));
    wrap.appendChild(el('div', { class: 'table-scroll' }, table(['Code', 'Name', 'Department', 'Semesters', ''], bodyRows)));
  }

  async function openCreateEdit(item) {
    const values = await openFormModal({
      title: item ? 'Edit program' : 'Add program',
      fields: [
        { name: 'department_id', label: 'Department', type: 'select', options: departments.map((d) => ({ value: d.id, label: d.name })) },
        { name: 'code', label: 'Code', type: 'text' },
        { name: 'name', label: 'Name', type: 'text' },
        { name: 'total_semesters', label: 'Total semesters', type: 'number' },
      ],
      initialValues: item || { total_semesters: 4 },
    });
    if (!values) return;
    values.department_id = Number(values.department_id);
    values.total_semesters = Number(values.total_semesters);
    try {
      if (item) await apiSend('PUT', `/admin/programs/${item.id}`, values);
      else await apiSend('POST', '/admin/programs', values);
      toast(`Program ${item ? 'updated' : 'created'}`);
      closeFormModal();
      renderTable((await apiGet('/admin/programs')).data);
    } catch (err) {
      if (err instanceof ApiError) { if (err.fields) formModalErrors(err); toast(err.message, 'error'); }
    }
  }

  async function doDelete(item) {
    const ok = await confirmDialog({ title: 'Remove program', message: `"${item.name}" will be deactivated if it has exam entries, or deleted otherwise.`, confirmLabel: 'Remove', danger: true });
    if (!ok) return;
    try {
      await apiSend('DELETE', `/admin/programs/${item.id}`);
      toast('Program removed');
      renderTable((await apiGet('/admin/programs')).data);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Could not delete', 'error');
    }
  }
}

async function renderSessionsCycles() {
  root.innerHTML = '<div class="skeleton" style="height:300px"></div>';
  const [sessionsRes, cyclesRes] = await Promise.all([apiGet('/admin/sessions'), apiGet('/admin/cycles')]);

  root.innerHTML = '';
  const sessionsHeader = el('div', { class: 'd-flex justify-content-between align-items-center mb-2' }, [
    el('h3', { class: 'h6 fw-semibold mb-0' }, 'Academic sessions'),
    el('button', { type: 'button', class: 'btn btn-primary btn-sm', onclick: () => openSessionModal() }, [el('i', { class: 'bi bi-plus-lg me-1' }), 'Add session']),
  ]);
  const sessionsWrap = el('div', { class: 'card-surface p-0 mb-4', id: 'sessionsWrap' });
  const cyclesHeader = el('div', { class: 'd-flex justify-content-between align-items-center mb-2' }, [
    el('h3', { class: 'h6 fw-semibold mb-0' }, 'Exam cycles'),
    el('button', { type: 'button', class: 'btn btn-primary btn-sm', onclick: () => openCycleModal() }, [el('i', { class: 'bi bi-plus-lg me-1' }), 'Add cycle']),
  ]);
  const cyclesWrap = el('div', { class: 'card-surface p-0', id: 'cyclesWrap' });
  const accessWrap = el('div', { class: 'mt-4', id: 'cycleAccessWrap' });

  root.append(sessionsHeader, sessionsWrap, cyclesHeader, cyclesWrap, accessWrap);
  let accessCycle = null;

  renderSessionsTable(sessionsRes.data);
  renderCyclesTable(cyclesRes.data);

  function renderSessionsTable(items) {
    sessionsWrap.innerHTML = '';
    const bodyRows = items.map((s) => el('tr', {}, [
      el('td', {}, s.label),
      el('td', {}, s.is_current ? el('span', { class: 'chip chip-open' }, 'Current') : ''),
      actionsCell(() => openSessionModal(s), null),
    ]));
    sessionsWrap.appendChild(el('div', { class: 'table-scroll' }, table(['Session', 'Current', ''], bodyRows)));
  }

  function renderCyclesTable(items) {
    cyclesWrap.innerHTML = '';
    const bodyRows = items.map((c) => el('tr', {}, [
      el('td', {}, `${c.title} – ${c.month_year}`),
      el('td', {}, c.session_label || ''),
      el('td', {}, `${ddmmyyyy(c.start_date)} – ${ddmmyyyy(c.end_date)}`),
      el('td', {}, deadlineCell(c)),
      el('td', {}, c.status === 'LOCKED' ? el('span', { class: 'chip chip-locked' }, [el('i', { class: 'bi bi-lock-fill me-1' }), 'Locked']) : el('span', { class: 'chip chip-open' }, 'Open')),
      el('td', { class: 'text-end text-nowrap' }, [
        el('button', { type: 'button', class: 'btn btn-sm btn-link', onclick: () => openCycleModal(c), title: 'Edit' }, el('i', { class: 'bi bi-pencil' })),
        el('button', {
          type: 'button', class: 'btn btn-sm btn-outline-secondary me-1',
          onclick: () => showCycleAccess(c), title: 'Department edit access',
        }, [el('i', { class: 'bi bi-building-lock me-1' }), 'Departments']),
        el('button', {
          type: 'button', class: 'btn btn-sm btn-outline-secondary',
          onclick: () => toggleCycleStatus(c),
        }, c.status === 'OPEN' ? [el('i', { class: 'bi bi-lock me-1' }), 'Lock'] : [el('i', { class: 'bi bi-unlock me-1' }), 'Unlock']),
      ]),
    ]));
    cyclesWrap.appendChild(el('div', { class: 'table-scroll' }, table(['Title', 'Session', 'Window', 'Submission deadline', 'Status', ''], bodyRows)));
  }

  function deadlineCell(c) {
    if (!c.submission_deadline) return el('span', { class: 'text-muted small' }, 'None');
    const passed = c.submission_deadline.slice(0, 10) < todayIso();
    return el('span', {}, [
      ddmmyyyy(c.submission_deadline),
      ' ',
      passed
        ? el('span', { class: 'chip chip-locked' }, [el('i', { class: 'bi bi-lock-fill me-1' }), 'Passed'])
        : el('span', { class: 'chip chip-open' }, 'Open'),
    ]);
  }

  // ---- Per-department edit access for one cycle ----------------------------
  async function showCycleAccess(cycle) {
    accessCycle = cycle;
    accessWrap.innerHTML = '<div class="skeleton" style="height:200px"></div>';
    let res;
    try {
      res = (await apiGet(`/admin/cycles/${cycle.id}/access`)).data;
    } catch (err) {
      accessWrap.innerHTML = '';
      toast(err instanceof ApiError ? err.message : 'Could not load department access', 'error');
      return;
    }
    const info = res.cycle;
    accessWrap.innerHTML = '';

    let note;
    if (info.status === 'LOCKED') {
      note = 'This cycle is locked for everyone. Unlock the cycle first; re-opening a single department does not override a full lock.';
    } else if (!info.submission_deadline) {
      note = 'No submission deadline is set, so every department can still add, edit and upload. Set one with the pencil (Edit) button.';
    } else if (info.deadline_passed) {
      note = `The deadline (${ddmmyyyy(info.submission_deadline)}) has passed. Departments are locked unless you re-open them below.`;
    } else {
      note = `Departments can make changes until the end of ${ddmmyyyy(info.submission_deadline)}. After that they are locked unless you re-open them.`;
    }

    const bodyRows = res.departments.map((d) => el('tr', {}, [
      el('td', {}, [el('div', { class: 'fw-semibold small' }, d.name), el('div', { class: 'text-muted', style: 'font-size:.75rem' }, d.code)]),
      el('td', {}, d.entry_count ? String(d.entry_count) : el('span', { class: 'text-muted' }, '0')),
      el('td', {}, accessChip(d)),
      el('td', { class: 'text-end text-nowrap' }, [
        el('button', {
          type: 'button', class: 'btn btn-sm btn-outline-primary me-1',
          onclick: () => grantAccess(d),
        }, [el('i', { class: 'bi bi-unlock me-1' }), d.grant_active ? 'Change' : 'Allow edits']),
        d.has_grant ? el('button', {
          type: 'button', class: 'btn btn-sm btn-outline-danger',
          onclick: () => revokeAccess(d),
        }, [el('i', { class: 'bi bi-lock me-1' }), 'Lock again']) : '',
      ]),
    ]));

    accessWrap.append(
      el('div', { class: 'd-flex justify-content-between align-items-center mb-2' }, [
        el('h3', { class: 'h6 fw-semibold mb-0' }, `Department edit access — ${cycle.title} – ${cycle.month_year}`),
        el('button', { type: 'button', class: 'btn btn-sm btn-link', onclick: () => { accessCycle = null; accessWrap.innerHTML = ''; } }, 'Close'),
      ]),
      el('p', { class: 'small text-muted mb-2' }, note),
      el('div', { class: 'card-surface p-0' }, el('div', { class: 'table-scroll' }, table(['Department', 'Entries', 'Access', ''], bodyRows))),
    );
    accessWrap.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function accessChip(d) {
    if (d.lock_reason === 'CYCLE_LOCKED') return el('span', { class: 'chip chip-locked' }, [el('i', { class: 'bi bi-lock-fill me-1' }), 'Cycle locked']);
    if (d.lock_reason === 'DEADLINE_PASSED') {
      const expired = d.has_grant && !d.grant_active ? ` (re-open ended ${ddmmyyyy(d.grant_until)})` : '';
      return el('span', { class: 'chip chip-locked' }, [el('i', { class: 'bi bi-lock-fill me-1' }), `Locked${expired}`]);
    }
    if (d.reopened) {
      return el('span', { class: 'chip chip-reappear' }, [el('i', { class: 'bi bi-unlock-fill me-1' }), d.unlocked_until ? `Re-opened until ${ddmmyyyy(d.unlocked_until)}` : 'Re-opened']);
    }
    if (d.grant_active) {
      return el('span', { class: 'chip chip-open' }, d.grant_until ? `Open · re-open granted until ${ddmmyyyy(d.grant_until)}` : 'Open · re-open granted');
    }
    return el('span', { class: 'chip chip-open' }, 'Open');
  }

  async function grantAccess(d) {
    const values = await openFormModal({
      title: `Allow edits — ${d.name}`,
      fields: [{
        name: 'unlocked_until', label: 'Allow until (optional)', type: 'date',
        hint: 'The department can add, edit and upload again until the end of this day. Leave empty to keep it open until you click "Lock again".',
      }],
      initialValues: { unlocked_until: d.grant_until ? d.grant_until.slice(0, 10) : '' },
      submitLabel: 'Allow edits',
    });
    if (!values) return;
    try {
      await apiSend('PUT', `/admin/cycles/${accessCycle.id}/access/${d.department_id}`, { unlocked_until: values.unlocked_until || null });
      toast(`${d.name} can edit again`);
      closeFormModal();
      showCycleAccess(accessCycle);
    } catch (err) {
      if (err instanceof ApiError) { if (err.fields) formModalErrors(err); toast(err.message, 'error'); }
    }
  }

  async function revokeAccess(d) {
    const ok = await confirmDialog({
      title: 'Lock department again',
      message: `${d.name} will no longer be able to add, edit or upload entries in this cycle once the deadline has passed.`,
      confirmLabel: 'Lock again', danger: true,
    });
    if (!ok) return;
    try {
      await apiSend('DELETE', `/admin/cycles/${accessCycle.id}/access/${d.department_id}`);
      toast(`${d.name} locked again`);
      showCycleAccess(accessCycle);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Could not update access', 'error');
    }
  }

  async function toggleCycleStatus(cycle) {
    try {
      await apiSend('PATCH', `/admin/cycles/${cycle.id}/status`, { status: cycle.status === 'OPEN' ? 'LOCKED' : 'OPEN' });
      toast(cycle.status === 'OPEN' ? 'Cycle locked' : 'Cycle unlocked');
      renderCyclesTable((await apiGet('/admin/cycles')).data);
      if (accessCycle && accessCycle.id === cycle.id) showCycleAccess(accessCycle);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Could not update cycle status', 'error');
    }
  }

  async function openSessionModal(item) {
    const values = await openFormModal({
      title: item ? 'Edit academic session' : 'Add academic session',
      fields: [{ name: 'label', label: 'Label', type: 'text', hint: 'e.g. 2026-27' }, { name: 'is_current', label: 'Make this the current session', type: 'checkbox' }],
      initialValues: item ? { label: item.label, is_current: !!Number(item.is_current) } : {},
    });
    if (!values) return;
    try {
      if (item) await apiSend('PUT', `/admin/sessions/${item.id}`, values);
      else await apiSend('POST', '/admin/sessions', values);
      toast(item ? 'Session updated' : 'Session created');
      closeFormModal();
      renderSessionsTable((await apiGet('/admin/sessions')).data);
    } catch (err) {
      if (err instanceof ApiError) { if (err.fields) formModalErrors(err); toast(err.message, 'error'); }
    }
  }

  async function openCycleModal(item) {
    const sessions = (await apiGet('/admin/sessions')).data;
    const values = await openFormModal({
      title: item ? 'Edit exam cycle' : 'Add exam cycle',
      fields: [
        { name: 'academic_session_id', label: 'Academic session', type: 'select', options: sessions.map((s) => ({ value: s.id, label: s.label })) },
        { name: 'title', label: 'Title', type: 'text' },
        { name: 'month_year', label: 'Month, Year', type: 'text', hint: 'e.g. May, 2026' },
        { name: 'start_date', label: 'Start date', type: 'date' },
        { name: 'end_date', label: 'End date', type: 'date' },
        {
          name: 'submission_deadline', label: 'Submission deadline (optional)', type: 'date',
          hint: 'Departments can add, edit and upload until the end of this day. After it they are locked unless you re-open them. Leave empty for no deadline.',
        },
      ],
      initialValues: item
        ? {
          academic_session_id: item.academic_session_id, title: item.title, month_year: item.month_year,
          start_date: item.start_date.slice(0, 10), end_date: item.end_date.slice(0, 10),
          submission_deadline: item.submission_deadline ? item.submission_deadline.slice(0, 10) : '',
        }
        : { title: 'End Semester Examination' },
    });
    if (!values) return;
    values.academic_session_id = Number(values.academic_session_id);
    values.submission_deadline = values.submission_deadline || null;
    try {
      if (item) await apiSend('PUT', `/admin/cycles/${item.id}`, values);
      else await apiSend('POST', '/admin/cycles', values);
      toast(item ? 'Exam cycle updated' : 'Exam cycle created');
      closeFormModal();
      renderCyclesTable((await apiGet('/admin/cycles')).data);
      if (item && accessCycle && accessCycle.id === item.id) showCycleAccess({ ...accessCycle, ...values });
    } catch (err) {
      if (err instanceof ApiError) { if (err.fields) formModalErrors(err); toast(err.message, 'error'); }
    }
  }
}

async function renderUsers() {
  root.innerHTML = '<div class="skeleton" style="height:300px"></div>';
  const [usersRes, metaRes] = await Promise.all([apiGet('/admin/users'), apiGet('/meta')]);
  const departments = metaRes.data.departments;

  const addBtn = el('button', { type: 'button', class: 'btn btn-primary' }, [el('i', { class: 'bi bi-plus-lg me-1' }), 'Add coordinator']);
  addBtn.addEventListener('click', () => openCreateModal());

  root.innerHTML = '';
  root.appendChild(el('div', { class: 'd-flex flex-column gap-3' }, [
    importCard({ resource: 'users', label: 'coordinators', onImported: async (d) => { downloadCredentials(d.created || [], d.emailed || 0); renderTable((await apiGet('/admin/users')).data); } }),
    el('div', { class: 'd-flex justify-content-end' }, addBtn),
    el('div', { class: 'card-surface p-0', id: 'usersWrap' }),
  ]));
  renderTable(usersRes.data);

  function renderTable(items) {
    const wrap = document.getElementById('usersWrap');
    wrap.innerHTML = '';
    const bodyRows = items.map((u) => el('tr', {}, [
      el('td', {}, u.name), el('td', {}, u.email), el('td', {}, u.role === 'EXAM_CELL' ? 'Exam Cell' : 'Coordinator'),
      el('td', {}, u.department_name || '—'),
      el('td', {}, u.is_active ? el('span', { class: 'chip chip-open' }, 'Active') : el('span', { class: 'chip chip-neutral' }, 'Inactive')),
      el('td', {}, u.last_login_at ? ddmmyyyy(u.last_login_at.slice(0, 10)) : '—'),
      el('td', {}, u.role === 'DEPT_COORDINATOR' ? el('div', { class: 'd-flex gap-2' }, [
        el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', onclick: () => toggleActive(u) }, u.is_active ? 'Deactivate' : 'Activate'),
        el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary', onclick: () => resetPassword(u) }, 'Reset password'),
      ]) : ''),
    ]));
    wrap.appendChild(el('div', { class: 'table-scroll' }, table(['Name', 'Email', 'Role', 'Department', 'Status', 'Last login', ''], bodyRows)));
  }

  // Temp passwords are only known now, so hand them over as a CSV the admin can keep.
  function downloadCredentials(created, emailed) {
    if (!created.length) return;
    const esc = (v) => `"${String(v).replace(/"/g, '""')}"`;
    const lines = [['Name', 'Email', 'Department', 'Temporary password', 'Email sent'].map(esc).join(',')]
      .concat(created.map((c) => [c.name, c.email, c.department, c.temp_password, c.email_sent ? 'Yes' : 'No'].map(esc).join(',')));
    const url = URL.createObjectURL(new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' }));
    const a = el('a', { href: url, download: 'Coordinator_Credentials.csv' });
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
    toast(`${emailed} of ${created.length} credential emails sent. Credentials CSV downloaded.`);
  }

  async function openCreateModal() {
    const values = await openFormModal({
      title: 'Add department coordinator',
      fields: [
        { name: 'name', label: 'Name', type: 'text' },
        { name: 'email', label: 'Email', type: 'email' },
        { name: 'department_id', label: 'Department', type: 'select', options: departments.map((d) => ({ value: d.id, label: d.name })) },
      ],
    });
    if (!values) return;
    values.department_id = Number(values.department_id);
    try {
      const res = await apiSend('POST', '/admin/users', values);
      toast('Coordinator created');
      closeFormModal();
      showTempPassword(res.data.email, res.data.temp_password, {});
      renderTable((await apiGet('/admin/users')).data);
    } catch (err) {
      if (err instanceof ApiError) { if (err.fields) formModalErrors(err); toast(err.message, 'error'); }
    }
  }

  async function toggleActive(user) {
    try {
      await apiSend('PUT', `/admin/users/${user.id}`, { is_active: !user.is_active });
      toast(user.is_active ? 'User deactivated' : 'User activated');
      renderTable((await apiGet('/admin/users')).data);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Could not update user', 'error');
    }
  }

  async function resetPassword(user) {
    try {
      const res = await apiSend('POST', `/admin/users/${user.id}/reset-password`);
      showTempPassword(user.email, res.data.temp_password, { emailSent: res.data.email_sent, emailError: res.data.email_error });
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Could not reset password', 'error');
    }
  }

  function showTempPassword(email, password, { emailSent, emailError } = {}) {
    let visible = false;
    const pwText = el('span', { class: 'flex-grow-1 text-break', style: 'font-family:monospace' }, '\u2022'.repeat(password.length));
    const eyeIcon = el('i', { class: 'bi bi-eye' });
    const eyeBtn = el('button', { type: 'button', class: 'btn btn-sm btn-link text-secondary p-0', title: 'Show / hide password', 'aria-label': 'Show or hide password' }, eyeIcon);
    eyeBtn.addEventListener('click', () => {
      visible = !visible;
      pwText.textContent = visible ? password : '\u2022'.repeat(password.length);
      eyeIcon.className = visible ? 'bi bi-eye-slash' : 'bi bi-eye';
    });
    const copyBtn = el('button', { type: 'button', class: 'btn btn-sm btn-link text-secondary p-0', title: 'Copy password', 'aria-label': 'Copy password' }, el('i', { class: 'bi bi-clipboard' }));
    copyBtn.addEventListener('click', () => {
      if (navigator.clipboard) navigator.clipboard.writeText(password);
      toast('Copied');
    });

    const banner = emailSent === true
      ? el('div', { class: 'alert alert-success py-2 small' }, ['An email with the new password was sent to ', el('strong', {}, email), '.'])
      : emailSent === false
        ? el('div', { class: 'alert alert-danger py-2 small' }, `The email could not be sent${emailError ? ` (${emailError})` : ''}. Share the password below manually.`)
        : '';

    const modalEl = el('div', { class: 'modal fade' }, el('div', { class: 'modal-dialog' }, el('div', { class: 'modal-content' }, [
      el('div', { class: 'modal-header' }, [el('h5', { class: 'modal-title' }, 'Temporary password'), el('button', { type: 'button', class: 'btn-close', 'data-bs-dismiss': 'modal' })]),
      el('div', { class: 'modal-body' }, [
        banner,
        el('p', {}, ['Temporary password for ', el('strong', {}, email), '. They will be required to change it on first login.']),
        el('div', { class: 'd-flex align-items-center gap-2 border rounded px-3 py-2' }, [pwText, eyeBtn, copyBtn]),
      ]),
      el('div', { class: 'modal-footer' }, el('button', { type: 'button', class: 'btn btn-primary', 'data-bs-dismiss': 'modal' }, 'Done')),
    ])));
    document.body.appendChild(modalEl);
    const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    modalEl.addEventListener('hidden.bs.modal', () => modalEl.remove());
    modal.show();
  }
}

async function renderBranding() {
  root.innerHTML = '<div class="skeleton" style="height:300px"></div>';
  const branding = (await apiGet('/admin/branding')).data;

  root.innerHTML = '';
  const form = el('form', { class: 'card-surface p-4 mb-4', style: 'max-width:28rem' }, [
    el('h3', { class: 'h6 fw-semibold mb-3' }, 'Controller details'),
    el('div', { class: 'mb-3' }, [
      el('label', { class: 'form-label' }, 'Controller name'),
      (() => {
        const ta = el('textarea', { class: 'form-control', name: 'controller_name', rows: '3', maxlength: '400', placeholder: 'One or more lines, e.g.\nProf. A. B. Name\n(Officiating)' });
        ta.value = branding.controller_name || '';
        return ta;
      })(),
      el('div', { class: 'form-text' }, 'Press Enter for a new line. Each line prints under the signature as written.'),
    ]),
    el('div', { class: 'mb-3' }, [el('label', { class: 'form-label' }, 'Controller title'), el('input', { class: 'form-control', name: 'controller_title', value: branding.controller_title || 'Controller of Examinations' })]),
    el('button', { type: 'submit', class: 'btn btn-primary' }, 'Save'),
  ]);
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      await apiSend('PUT', '/admin/branding', {
        controller_name: form.querySelector('[name="controller_name"]').value,
        controller_title: form.querySelector('[name="controller_title"]').value,
      });
      toast('Branding updated');
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Could not update branding', 'error');
    }
  });

  const logoCard = brandingImageCard({
    kind: 'logo',
    label: 'Logo',
    help: 'PNG or JPG, up to 1MB. Appears at the top of each date sheet PDF.',
    hasImage: Boolean(branding.logo_path),
    extraClass: 'mb-4',
  });
  const sigCard = brandingImageCard({
    kind: 'signature',
    label: 'Signature',
    help: "PNG or JPG, up to 1MB. Appears above the Controller's name on each date sheet PDF.",
    hasImage: Boolean(branding.signature_path),
    extraClass: '',
  });

  root.append(form, logoCard, sigCard);
}

function brandingImageCard({ kind, label, help, hasImage, extraClass }) {
  const lower = label.toLowerCase();
  const input = el('input', { type: 'file', accept: 'image/png,image/jpeg', class: 'd-none' });
  const preview = el('div', {
    class: 'border rounded d-flex align-items-center justify-content-center mb-3 bg-white',
    style: 'height:120px;overflow:hidden',
  });
  const uploadBtn = el('button', { type: 'button', class: 'btn btn-outline-secondary', onclick: () => input.click() });
  const removeBtn = el('button', { type: 'button', class: 'btn btn-outline-danger', onclick: remove }, 'Remove');

  function render(present) {
    preview.innerHTML = '';
    if (present) {
      // Cache-bust so a fresh upload replaces the old preview.
      preview.appendChild(el('img', {
        src: `/api/admin/branding/${kind}?t=${Date.now()}`,
        alt: `Current ${lower}`,
        style: 'max-height:100%;max-width:100%;object-fit:contain',
        // Setting points at a file that is gone from disk: treat it as not uploaded.
        onerror: () => render(false),
      }));
    } else {
      preview.appendChild(el('span', { class: 'small text-muted' }, `No ${lower} uploaded`));
    }
    uploadBtn.textContent = present ? `Replace ${lower}` : `Upload ${lower}`;
    removeBtn.classList.toggle('d-none', !present);
  }

  input.addEventListener('change', async () => {
    const file = input.files[0];
    input.value = '';
    if (!file) return;
    const fd = new FormData();
    fd.append('file', file);
    try {
      await apiUpload(`/admin/branding/${kind}`, fd);
      toast(`${label} uploaded`);
      render(true);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Upload failed', 'error');
    }
  });

  async function remove() {
    const ok = await confirmDialog({
      title: `Remove ${lower}`,
      message: `The ${lower} will no longer appear on date sheet PDFs.`,
      confirmLabel: 'Remove',
      danger: true,
    });
    if (!ok) return;
    try {
      await apiSend('DELETE', `/admin/branding/${kind}`);
      toast(`${label} removed`);
      render(false);
    } catch (err) {
      toast(err instanceof ApiError ? err.message : `Could not remove ${lower}`, 'error');
    }
  }

  render(hasImage);

  return el('div', { class: `card-surface p-4 ${extraClass}`, style: 'max-width:28rem' }, [
    el('h3', { class: 'h6 fw-semibold mb-2' }, label),
    el('p', { class: 'small text-muted' }, help),
    preview,
    input,
    el('div', { class: 'd-flex gap-2' }, [uploadBtn, removeBtn]),
  ]);
}

async function renderAuditLog(page = 1) {
  root.innerHTML = '<div class="skeleton" style="height:300px"></div>';
  const res = await apiGet(`/admin/audit-logs${buildQuery({ page, page_size: 50 })}`);
  const rows = res.data;
  const meta = res.meta;

  root.innerHTML = '';
  if (!rows.length) {
    root.appendChild(el('p', { class: 'text-muted mb-0' }, 'No audit log entries yet.'));
    return;
  }

  const bodyRows = rows.map((r) => el('tr', {}, [
    el('td', {}, new Date(r.created_at.replace(' ', 'T') + '+05:30').toLocaleString('en-IN')),
    el('td', {}, r.user_name || 'System'),
    el('td', {}, r.action),
    el('td', {}, r.entity ? `${r.entity}${r.entity_id ? ' #' + r.entity_id : ''}` : '—'),
    el('td', {}, r.ip || '—'),
  ]));

  const totalPages = Math.max(1, Math.ceil(meta.total / meta.page_size));
  root.appendChild(el('div', { class: 'card-surface p-0 mb-2' }, el('div', { class: 'table-scroll' }, table(['Time', 'User', 'Action', 'Entity', 'IP'], bodyRows))));
  if (totalPages > 1) {
    root.appendChild(el('div', { class: 'd-flex justify-content-between align-items-center small text-muted' }, [
      el('span', {}, `Page ${meta.page} of ${totalPages} (${meta.total} total)`),
      el('div', { class: 'd-flex gap-2' }, [
        el('button', { class: 'btn btn-sm btn-outline-secondary', disabled: page <= 1 ? 'disabled' : undefined, onclick: () => renderAuditLog(page - 1) }, 'Previous'),
        el('button', { class: 'btn btn-sm btn-outline-secondary', disabled: page >= totalPages ? 'disabled' : undefined, onclick: () => renderAuditLog(page + 1) }, 'Next'),
      ]),
    ]));
  }
}

// ---- Duty staff (invigilation pool) ------------------------------------------------------
async function renderStaff() {
  root.innerHTML = '<div class="skeleton" style="height:300px"></div>';
  const [staffRes, metaRes] = await Promise.all([apiGet('/admin/staff'), apiGet('/meta')]);
  const departments = metaRes.data.departments;
  let items = staffRes.data;
  let query = '';

  const addBtn = el('button', { type: 'button', class: 'btn btn-primary' }, [el('i', { class: 'bi bi-plus-lg me-1' }), 'Add staff']);
  addBtn.addEventListener('click', () => openCreateEdit());
  const search = el('input', { type: 'search', class: 'form-control', placeholder: 'Search name, code, department…', style: 'max-width: 320px;' });
  search.addEventListener('input', () => { query = search.value.trim().toLowerCase(); renderTable(); });

  root.innerHTML = '';
  root.appendChild(el('div', { class: 'd-flex flex-column gap-3' }, [
    el('p', { class: 'text-muted small mb-0' }, [
      'Invigilation duties rotate over the active staff listed here. Assign them on the ',
      el('a', { href: '/duties' }, 'Invigilation Duties'), ' page.',
    ]),
    importCard({ resource: 'staff', label: 'staff', onImported: refresh }),
    el('div', { class: 'd-flex flex-wrap justify-content-between gap-2' }, [search, addBtn]),
    el('div', { class: 'card-surface p-0', id: 'staffWrap' }),
  ]));
  renderTable();

  async function refresh() {
    items = (await apiGet('/admin/staff')).data;
    renderTable();
  }

  function renderTable() {
    const wrap = document.getElementById('staffWrap');
    wrap.innerHTML = '';
    const list = items.filter((s) => !query || `${s.employee_code} ${s.name} ${s.department_name || ''} ${s.designation || ''}`.toLowerCase().includes(query));
    if (!list.length) {
      wrap.appendChild(el('p', { class: 'text-muted mb-0 p-3' }, items.length ? 'No staff match this search.' : 'No staff yet. Add them one by one or import the Excel template.'));
      return;
    }
    const bodyRows = list.map((s) => el('tr', { class: Number(s.is_active) ? '' : 'text-muted' }, [
      el('td', {}, s.employee_code), el('td', {}, s.name), el('td', {}, s.department_name || '—'), el('td', {}, s.designation || '—'),
      el('td', { class: 'small' }, [s.email || '', s.email && s.phone ? el('br') : '', s.phone || '']),
      el('td', {}, String(s.duty_count)),
      el('td', {}, Number(s.is_active) ? el('span', { class: 'chip chip-open' }, 'Active') : el('span', { class: 'chip chip-neutral' }, 'Inactive')),
      el('td', { class: 'text-end text-nowrap' }, [
        el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary me-1', onclick: () => toggleActive(s) }, Number(s.is_active) ? 'Deactivate' : 'Activate'),
        el('button', { type: 'button', class: 'btn btn-sm btn-link', title: 'Edit', onclick: () => openCreateEdit(s) }, el('i', { class: 'bi bi-pencil' })),
        el('button', { type: 'button', class: 'btn btn-sm btn-link text-danger', title: 'Remove', onclick: () => doDelete(s) }, el('i', { class: 'bi bi-trash' })),
      ]),
    ]));
    wrap.appendChild(el('div', { class: 'table-scroll' }, table(['Code', 'Name', 'Department', 'Designation', 'Contact', 'Duties', 'Status', ''], bodyRows)));
  }

  async function openCreateEdit(item) {
    const values = await openFormModal({
      title: item ? 'Edit staff member' : 'Add staff member',
      fields: [
        { name: 'employee_code', label: 'Employee code', type: 'text' },
        { name: 'name', label: 'Name', type: 'text' },
        { name: 'department_id', label: 'Department', type: 'select', options: departments.map((d) => ({ value: d.id, label: d.name })), hint: 'Leave unselected for staff outside any department.' },
        { name: 'designation', label: 'Designation', type: 'text' },
        { name: 'email', label: 'Email', type: 'email' },
        { name: 'phone', label: 'Phone', type: 'text' },
      ],
      initialValues: item || {},
    });
    if (!values) return;
    values.department_id = values.department_id ? Number(values.department_id) : '';
    try {
      if (item) await apiSend('PUT', `/admin/staff/${item.id}`, values);
      else await apiSend('POST', '/admin/staff', values);
      toast(`Staff member ${item ? 'updated' : 'added'}`);
      closeFormModal();
      await refresh();
    } catch (err) {
      if (err instanceof ApiError) { if (err.fields) formModalErrors(err); toast(err.message, 'error'); }
    }
  }

  async function toggleActive(s) {
    try {
      await apiSend('PUT', `/admin/staff/${s.id}`, { is_active: !Number(s.is_active) });
      toast(Number(s.is_active) ? 'Staff member deactivated' : 'Staff member activated');
      await refresh();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Could not update', 'error');
    }
  }

  async function doDelete(s) {
    const ok = await confirmDialog({
      title: 'Remove staff member',
      message: `"${s.name}" will be deactivated if they have duties on record, or deleted otherwise.`,
      confirmLabel: 'Remove', danger: true,
    });
    if (!ok) return;
    try {
      const res = await apiSend('DELETE', `/admin/staff/${s.id}`);
      toast(res.data.deactivated ? 'Staff member deactivated (has duty history)' : 'Staff member removed');
      await refresh();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Could not delete', 'error');
    }
  }
}

// ---- Rooms & seating capacity -------------------------------------------------------------
async function renderRooms() {
  root.innerHTML = '<div class="skeleton" style="height:300px"></div>';
  let items = (await apiGet('/admin/rooms')).data;
  let query = '';

  const addBtn = el('button', { type: 'button', class: 'btn btn-primary' }, [el('i', { class: 'bi bi-plus-lg me-1' }), 'Add room']);
  addBtn.addEventListener('click', () => openCreateEdit());
  const search = el('input', { type: 'search', class: 'form-control', placeholder: 'Search centre, floor, room…', style: 'max-width: 320px;' });
  search.addEventListener('input', () => { query = search.value.trim().toLowerCase(); renderTable(); });
  const summary = el('div', { class: 'small text-muted' });

  root.innerHTML = '';
  root.appendChild(el('div', { class: 'd-flex flex-column gap-3' }, [
    el('p', { class: 'text-muted small mb-0' }, [
      'Examination rooms and their seating capacity. Choose the rooms for each exam cycle and allot the seating automatically on the ',
      el('a', { href: '/duties' }, 'Invigilation Duties'), ' page. Students of one paper get at most one seat per desk, so ',
      el('b', {}, 'Desks'), ' is also the most students of one paper a room takes. Rooms are filled in the ', el('b', {}, 'Order'), ' shown (lowest first).',
    ]),
    importCard({ resource: 'rooms', label: 'rooms', onImported: refresh }),
    el('div', { class: 'd-flex flex-wrap justify-content-between align-items-center gap-2' }, [el('div', { class: 'd-flex flex-wrap align-items-center gap-3' }, [search, summary]), addBtn]),
    el('div', { class: 'card-surface p-0', id: 'roomsWrap' }),
  ]));
  renderTable();

  async function refresh() {
    items = (await apiGet('/admin/rooms')).data;
    renderTable();
  }

  function renderTable() {
    const active = items.filter((r) => r.is_active);
    summary.textContent = `${active.length} active room(s), ${active.reduce((n, r) => n + r.capacity, 0)} seats`;
    const wrap = document.getElementById('roomsWrap');
    wrap.innerHTML = '';
    const list = items.filter((r) => !query || `${r.centre} ${r.floor || ''} ${r.name} ${r.notes || ''}`.toLowerCase().includes(query));
    if (!list.length) {
      wrap.appendChild(el('p', { class: 'text-muted mb-0 p-3' }, items.length ? 'No rooms match this search.' : 'No rooms yet. Add them one by one or upload the Excel (the old Seating Capacity sheet works too).'));
      return;
    }
    const rows = [];
    let centre = null;
    list.forEach((r) => {
      if (r.centre !== centre) {
        centre = r.centre;
        const inCentre = list.filter((x) => x.centre === centre);
        rows.push(el('tr', { class: 'table-light' }, el('td', { colspan: '9', class: 'fw-semibold small' },
          `${centre} · ${inCentre.length} room(s) · ${inCentre.filter((x) => x.is_active).reduce((n, x) => n + x.capacity, 0)} seats`)));
      }
      rows.push(el('tr', { class: r.is_active ? '' : 'text-muted' }, [
        el('td', { class: 'small' }, String(r.sort_order)),
        el('td', {}, [el('div', { class: 'fw-semibold' }, r.name), el('div', { class: 'small text-muted' }, r.label)]),
        el('td', { class: 'small' }, r.floor || '—'),
        el('td', {}, String(r.desks)),
        el('td', {}, r.seats_per_desk ? String(r.seats_per_desk) : 'mixed'),
        el('td', { class: 'fw-semibold' }, String(r.capacity)),
        el('td', {}, String(r.paper_limit)),
        el('td', {}, r.is_active ? el('span', { class: 'chip chip-open' }, 'Active') : el('span', { class: 'chip chip-neutral' }, 'Inactive')),
        el('td', { class: 'text-end text-nowrap' }, [
          el('button', { type: 'button', class: 'btn btn-sm btn-outline-secondary me-1', onclick: () => toggleActive(r) }, r.is_active ? 'Deactivate' : 'Activate'),
          el('button', { type: 'button', class: 'btn btn-sm btn-link', title: 'Edit', onclick: () => openCreateEdit(r) }, el('i', { class: 'bi bi-pencil' })),
          el('button', { type: 'button', class: 'btn btn-sm btn-link text-danger', title: 'Delete', onclick: () => doDelete(r) }, el('i', { class: 'bi bi-trash' })),
        ]),
      ]));
    });
    wrap.appendChild(el('div', { class: 'table-scroll' }, table(['Order', 'Room / Class', 'Floor', 'Desks', 'Seats / desk', 'Capacity', 'Max per paper', 'Status', ''], rows)));
  }

  async function openCreateEdit(item) {
    const values = await openFormModal({
      title: item ? `Edit room · ${item.label}` : 'Add room',
      fields: [
        { name: 'centre', label: 'Centre (building)', type: 'text', hint: 'e.g. DDE, Aryabhatta, PMMMNMTT' },
        { name: 'floor', label: 'Floor', type: 'text', hint: 'Optional, e.g. B Floor, Second Floor Department of Chemistry' },
        { name: 'name', label: 'Room / Class', type: 'text', hint: 'e.g. Room No. 02, T-332, Computer Lab' },
        { name: 'desks', label: 'Desks', type: 'number' },
        { name: 'seats_per_desk', label: 'Seats per desk', type: 'number', hint: 'Leave blank for a room with mixed desks and give the capacity instead.' },
        { name: 'capacity', label: 'Seating capacity', type: 'number', hint: 'Blank = desks × seats per desk.' },
        { name: 'sort_order', label: 'Order', type: 'number', hint: 'Automatic allotment fills rooms in this order (lowest first). Blank = after the last room.' },
        { name: 'notes', label: 'Notes', type: 'text' },
      ],
      initialValues: item ? { ...item, seats_per_desk: item.seats_per_desk ?? '' } : {},
    });
    if (!values) return;
    ['desks', 'seats_per_desk', 'capacity', 'sort_order'].forEach((k) => { values[k] = values[k] === '' || values[k] == null ? '' : Number(values[k]); });
    if (item) {
      // Desks or seats changed but the old capacity left as it was: recompute it from desks × seats.
      const deskChanged = values.desks !== item.desks || values.seats_per_desk !== (item.seats_per_desk ?? '');
      if (values.capacity === '' || (deskChanged && values.capacity === item.capacity && values.seats_per_desk !== '')) delete values.capacity;
    }
    try {
      if (item) await apiSend('PUT', `/admin/rooms/${item.id}`, values);
      else await apiSend('POST', '/admin/rooms', values);
      toast(`Room ${item ? 'updated' : 'added'}`);
      closeFormModal();
      await refresh();
    } catch (err) {
      if (err instanceof ApiError) { if (err.fields) formModalErrors(err); toast(err.message, 'error'); }
    }
  }

  async function toggleActive(r) {
    try {
      await apiSend('PUT', `/admin/rooms/${r.id}`, { is_active: !r.is_active });
      toast(r.is_active ? 'Room deactivated' : 'Room activated');
      await refresh();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Could not update', 'error');
    }
  }

  async function doDelete(r) {
    const ok = await confirmDialog({
      title: 'Delete room',
      message: `"${r.label}" will be removed from the room list and from every exam cycle's room choice. Seating already allotted is not changed.`,
      confirmLabel: 'Delete', danger: true,
    });
    if (!ok) return;
    try {
      await apiSend('DELETE', `/admin/rooms/${r.id}`);
      toast('Room deleted');
      await refresh();
    } catch (err) {
      toast(err instanceof ApiError ? err.message : 'Could not delete', 'error');
    }
  }
}

const renderers = {
  rooms: renderRooms,
  staff: renderStaff,
  departments: renderDepartments,
  programs: renderPrograms,
  'time-slots': renderTimeSlots,
  'sessions-cycles': renderSessionsCycles,
  users: renderUsers,
  branding: renderBranding,
  'audit-log': () => renderAuditLog(1),
};

(renderers[tab] || renderDepartments)().catch((err) => {
  console.error(err);
  toast('Could not load this tab. Please refresh.', 'error');
});

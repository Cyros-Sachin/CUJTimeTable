// Home: where this exam stands, step by step, and the next thing to do.

import { apiGet, buildQuery } from './api.js';
import { ddmmyyyy, el, toast } from './ui.js';
import { setupCyclePicker } from './cycle.js';
import { todayIso } from './pdf-options.js';

const $ = (id) => document.getElementById(id);
const plural = (n, one, many = `${one}s`) => `${n} ${n === 1 ? one : many}`;
const hasEmail = (l) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test((l.email || '').trim());

let user = null;
let cycles = [];
let turn = 0; // drops answers of an exam that is no longer selected

function fact(label, value, bad = false) {
  return el('div', {}, [el('dt', {}, label), el('dd', bad ? { class: 'bad' } : {}, String(value))]);
}

/** steps: { name, state, done, optional, links: [[label, href], …] } */
function renderSteps(steps) {
  // An optional step is passed over once any later step is done.
  const next = steps.findIndex((s, i) => !s.done && !(s.optional && steps.slice(i + 1).some((x) => x.done)));
  const wrap = $('stepsWrap');
  wrap.innerHTML = '';
  wrap.appendChild(el('ol', { class: 'steps' }, steps.map((s, i) => el('li', {
    class: `step${s.done ? ' done' : ''}${i === next ? ' next' : ''}`, ...(i === next ? { 'aria-current': 'step' } : {}),
  }, [
    el('div', { class: 'step-mark' }, s.done ? el('i', { class: 'bi bi-check-lg', role: 'img', 'aria-label': 'Done' }) : String(i + 1)),
    el('div', {}, [el('div', { class: 'step-name' }, s.name), el('div', { class: 'step-state' }, s.state)]),
    el('div', { class: 'd-flex flex-wrap gap-2' }, s.links.map(([label, href], k) => el('a', {
      href, class: `btn ${i === next && k === 0 ? 'btn-primary' : 'btn-outline-secondary'}`,
    }, label))),
  ]))));
}

function cellSteps(cycle, stats, duties, rolls) {
  const t = duties.totals;
  const departments = stats.department_status;
  const submitted = departments.filter((d) => d.groups_with_entries > 0).length;
  const open = cycle.submission_deadline && cycle.submission_deadline.slice(0, 10) >= todayIso();
  const centres = (duties.centre_deputies || []).filter((c) => c.in_use);
  const missing = (duties.superintendent ? 0 : 1) + centres.filter((c) => !c.deputy).length;
  const short = t.shortfall + t.reserve_shortfall + (t.deputy_shortfall || 0);
  const published = duties.roster.status === 'PUBLISHED';
  const onDuty = duties.staff_load.filter((l) => l.total > 0 || l.deputy_centre || l.is_superintendent);
  const sent = onDuty.filter((l) => l.letter_email?.status === 'SENT' && !l.letter_email.changed).length;
  const sendable = onDuty.filter(hasEmail).length;
  const paid = duties.staff_load.filter((l) => l.remuneration.invigilator + l.remuneration.invigilator_left > 0);
  const finished = paid.filter((l) => l.remuneration.invigilator_left + l.remuneration.reserve_left === 0);
  const paidSent = finished.filter((l) => l.remuneration.status === 'SENT' && !l.remuneration.changed).length;
  const days = [...duties.slots, ...(duties.reappear || [])].map((s) => s.exam_date).sort();
  const over = days.length > 0 && days[days.length - 1] < todayIso();

  return [
    {
      name: 'Collect the papers',
      state: stats.entries ? `${plural(stats.entries, 'paper')} from ${submitted} of ${departments.length} departments${open ? `. Open until ${ddmmyyyy(cycle.submission_deadline.slice(0, 10))}` : ''}` : 'No papers yet',
      done: stats.entries > 0 && !open,
      links: [['All papers', '/datesheets']],
    },
    {
      name: 'Upload roll lists', optional: true,
      state: rolls.programmes.length ? `${rolls.with_rolls} of ${rolls.programmes.length} programme semesters have roll numbers` : 'Needs papers first',
      done: rolls.programmes.length > 0 && rolls.with_rolls === rolls.programmes.length,
      links: [['Roll lists', '/seating/rolls']],
    },
    {
      name: 'Allot rooms and seats',
      state: t.slots ? `${t.slots_with_seating} of ${plural(t.slots, 'session')} seated` : 'Needs papers first',
      done: t.slots > 0 && t.slots_with_seating === t.slots,
      links: [['Rooms & seats', '/seating']],
    },
    {
      name: 'Choose the Superintendents',
      state: missing ? `${missing} still to choose` : `Superintendent and ${plural(centres.length, 'deputy', 'deputies')} chosen`,
      done: t.slots > 0 && missing === 0,
      links: [['Superintendents', '/duties/superintendents']],
    },
    {
      name: 'Make and publish the duties',
      state: !t.assigned ? 'Not made yet' : `${t.assigned} duties given${short ? `, ${short} still empty` : ''}. ${published ? 'Published' : 'Not published yet'}`,
      done: t.assigned > 0 && published,
      links: [['Duty chart', '/duties']],
    },
    {
      name: 'Send the duty letters',
      state: !t.assigned ? 'Needs the duties first' : `${sent} of ${onDuty.length} sent${onDuty.length > sendable ? `. ${onDuty.length - sendable} have no email address` : ''}`,
      done: published && sendable > 0 && sent >= sendable,
      links: [['Duty letters', '/duties/letters']],
    },
    {
      name: 'Print for the exam days',
      state: days.length ? `Exams from ${ddmmyyyy(days[0])} to ${ddmmyyyy(days[days.length - 1])}` : 'Needs papers first',
      done: over && published,
      links: [['Attendance sheets', '/duties/attendance'], ['Seating plan', '/seating/print']],
    },
    {
      name: 'Send the remuneration forms',
      state: finished.length ? `${paidSent} of ${finished.length} sent to staff who have finished` : 'Opens when staff finish their duties',
      done: over && finished.length > 0 && paidSent === finished.length,
      links: [['Remuneration', '/duties/remuneration']],
    },
  ];
}

function renderDepartments(list) {
  const wrap = $('deptStatusWrap');
  wrap.innerHTML = '';
  const none = list.filter((d) => !d.groups_with_entries).length;
  wrap.appendChild(el('div', { class: 'card-surface p-4' }, [
    el('h2', { class: 'h6 fw-semibold mb-1' }, 'Papers from each department'),
    el('p', { class: 'text-muted mb-2' }, none ? `${plural(none, 'department has', 'departments have')} not added any papers for this exam.` : 'Every department has added papers.'),
    el('div', { class: 'table-scroll' }, el('table', { class: 'table align-middle' }, [
      el('thead', {}, el('tr', {}, ['Department', 'Programme semesters', 'Last change'].map((h) => el('th', {}, h)))),
      el('tbody', {}, list.map((d) => el('tr', {}, [
        el('td', {}, d.name),
        el('td', {}, d.groups_with_entries > 0 ? String(d.groups_with_entries) : el('span', { class: 'chip chip-reappear' }, 'No papers')),
        el('td', { class: 'text-muted' }, d.last_updated ? ddmmyyyy(d.last_updated.slice(0, 10)) : ''),
      ]))),
    ])),
  ]));
}

function renderCoordinator(cycle, stats) {
  const locked = cycle.can_edit === false;
  const deadline = cycle.submission_deadline ? ddmmyyyy(cycle.submission_deadline.slice(0, 10)) : null;
  if (locked || deadline) {
    $('lockBanner').appendChild(el('div', { class: `notice${locked ? ' warn' : ''}` }, el('span', {}, locked
      ? 'This exam is closed for changes. You can still view and print. Contact the Exam Cell if something must be corrected.'
      : (cycle.reopened ? 'The Exam Cell has re-opened this exam for your department.' : `Last day to add or change papers: ${deadline}.`))));
  }
  renderSteps([
    {
      name: 'Add your papers', done: stats.entries > 0,
      state: stats.entries ? `${plural(stats.entries, 'paper')} in ${plural(stats.programs_covered, 'programme')}` : 'Type them one by one, or upload an Excel file',
      links: locked ? [] : [['Add a paper', '/entries/new'], ['Upload from Excel', '/datesheets/upload']],
    },
    { name: 'Check dates and timings', state: 'Look through the list and correct any mistakes', done: false, links: [['All papers', '/datesheets']] },
    { name: 'Print the date sheet', state: 'Preview or download the PDF', done: false, links: [['Print date sheets', '/datesheets/program']] },
  ]);
}

async function load(cycleId) {
  const mine = ++turn;
  const cycle = cycles.find((c) => c.id === cycleId);
  const q = buildQuery({ cycle_id: cycleId });
  const cell = user.role === 'EXAM_CELL';
  const [stats, duties, rolls] = (await Promise.all([
    apiGet(`/dashboard/stats${q}`),
    ...(cell ? [apiGet(`/duties${q}`), apiGet(`/duties/rolls${q}`)] : []),
  ])).map((r) => r.data);
  if (mine !== turn) return;

  $('lockBanner').innerHTML = '';
  $('statCards').innerHTML = '';
  $('statCards').append(
    fact('Papers', stats.entries),
    fact('Programmes', stats.programs_covered),
    fact('Next exam day', stats.next_exam_date ? ddmmyyyy(stats.next_exam_date) : 'None ahead'),
    fact('Clashes stopped this week', stats.clashes_blocked_week),
  );
  if (cell) {
    renderSteps(cellSteps(cycle, stats, duties, rolls));
    renderDepartments(stats.department_status);
  } else {
    renderCoordinator(cycle, stats);
  }
}

const failed = (err) => {
  console.error(err);
  $('stepsWrap').innerHTML = '';
  $('stepsWrap').appendChild(el('p', { class: 'text-danger p-3 mb-0' }, 'The exam’s progress could not be loaded. Refresh the page to try again.'));
  toast('Could not load the home page. Please refresh.', 'error');
};

async function init() {
  user = (await apiGet('/auth/me')).data;
  cycles = user.role === 'EXAM_CELL' ? (await apiGet('/admin/cycles')).data : (await apiGet('/meta')).data.cycles;
  const id = setupCyclePicker(cycles, (next) => load(next).catch(failed));
  if (id) { await load(id); return; }
  $('stepsWrap').innerHTML = '';
  $('stepsWrap').appendChild(el('p', { class: 'p-4 mb-0' }, user.role === 'EXAM_CELL'
    ? ['There is no exam yet. ', el('a', { href: '/admin/sessions-cycles' }, 'Create the first exam'), ' to begin.']
    : 'No exam is open right now. The Exam Cell will open one.'));
}

init().catch(failed);
